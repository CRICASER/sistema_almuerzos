const CACHE_NAME = 'sena-almuerzos-static-v3';

const STATIC_ASSETS = [
    './offline.html',
    './manifest.json',
    './assets/css/estilos.css',
    './assets/img/icon-192.png?v=2',
    './assets/img/icon-512.png?v=2'
];

function esNetworkOnlyRequest(request, url) {
    if (request.method === 'POST') return true;
    const path = url.pathname || '';
    return (
        path.includes('.php') ||
        path.includes('/api/') ||
        path.includes('ver_comprobante') ||
        path.includes('/uploads/')
    );
}

function esNetworkFirstAsset(url) {
    const path = url.pathname || '';
    return path.endsWith('/assets/css/estilos.css') || path.endsWith('/manifest.json') || path === '/manifest.json';
}

self.addEventListener('install', event => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(cache => cache.addAll(STATIC_ASSETS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', event => {
    event.waitUntil(self.clients.claim());
    event.waitUntil(
        caches.keys().then(keys => Promise.all(
            keys.filter(key => key !== CACHE_NAME).map(key => caches.delete(key))
        ))
    );
});

self.addEventListener('fetch', event => {
    const request = event.request;
    const url = new URL(request.url);

    // 1) NetworkOnly estricto: POST, .php, /api/, ver_comprobante, uploads/
    if (esNetworkOnlyRequest(request, url)) {
        event.respondWith(
            fetch(request).catch(() => {
                if (request.method === 'GET' && (url.pathname.endsWith('.php') || url.pathname === '/' || url.pathname.endsWith('/'))) {
                    return caches.match('./offline.html');
                }
                return new Response(JSON.stringify({ success: false, error: 'offline' }), {
                    status: 503,
                    headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' }
                });
            })
        );
        return;
    }

    // 2) NetworkFirst para estilos.css y manifest.json (evita CSS/manifest obsoleto)
    if (esNetworkFirstAsset(url)) {
        event.respondWith(
            fetch(request).then(networkResponse => {
                if (networkResponse && networkResponse.ok) {
                    const clone = networkResponse.clone();
                    caches.open(CACHE_NAME).then(cache => cache.put(request, clone)).catch(() => {});
                }
                return networkResponse;
            }).catch(() => caches.match(request).then(cached => cached || caches.match('./offline.html')))
        );
        return;
    }

    // 3) Navegaciones HTML/PHP-like: NetworkFirst con fallback offline
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).then(response => {
                if (response && response.ok && (response.headers.get('content-type') || '').includes('text/html')) {
                    const clone = response.clone();
                    caches.open(CACHE_NAME).then(cache => cache.put(request, clone)).catch(() => {});
                }
                return response;
            }).catch(() => caches.match(request).then(cached => cached || caches.match('./offline.html')))
        );
        return;
    }

    // 4) Assets estáticos: CacheFirst con actualización en background
    const assetPattern = /\.(css|js|png|jpg|jpeg|svg|webp|ico|woff2?|ttf|eot)$/i;
    if (assetPattern.test(url.pathname)) {
        event.respondWith(
            caches.match(request).then(cached => {
                const networkFetch = fetch(request).then(networkResponse => {
                    if (networkResponse && networkResponse.ok) {
                        const clone = networkResponse.clone();
                        caches.open(CACHE_NAME).then(cache => cache.put(request, clone)).catch(() => {});
                    }
                    return networkResponse;
                }).catch(() => cached);
                return cached || networkFetch;
            })
        );
        return;
    }

    // 5) Default: stale-while-revalidate ligero
    event.respondWith(
        caches.match(request).then(cached => {
            const networkFetch = fetch(request).then(networkResponse => {
                if (networkResponse && networkResponse.ok && request.method === 'GET') {
                    const clone = networkResponse.clone();
                    caches.open(CACHE_NAME).then(cache => cache.put(request, clone)).catch(() => {});
                }
                return networkResponse;
            }).catch(() => cached);
            return cached || networkFetch;
        })
    );
});
