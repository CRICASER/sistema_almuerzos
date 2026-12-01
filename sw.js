const CACHE_NAME = 'sena-almuerzos-static-v2';

// Assets estáticos para cachear durante la instalación
const STATIC_ASSETS = [
    './offline.html',
    './manifest.json',
    './assets/css/estilos.css',
    './assets/img/icon-192.png?v=2',
    './assets/img/icon-512.png?v=2'
];

// URLs y patrones que deben usar NetworkOnly estricto
// POST, .php, /api/, ver_comprobante, uploads/, logout
const PATTERNS_NETWORK_ONLY = [
    '.php',
    '/api/',
    'ver_comprobante',
    '/uploads/',
    'logout'
];

self.addEventListener('install', event => {
    // Pre-cargar assets estáticos en caché
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then(cache => cache.addAll(STATIC_ASSETS))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', event => {
    // Tomar el control de todas las ventanas/cliente inmediatamente
    event.waitUntil(self.clients.claim());

    // Purga automática de todas las versiones de caché distintas a CACHE_NAME
    event.waitUntil(
        caches.keys().then(keys => {
            return Promise.all(keys
                .filter(key => key !== CACHE_NAME)
                .map(key => caches.delete(key))
            );
        })
    );
});

// Helper: verificar si una URL coincide con algún patrón network-only
function esNetworkOnly(url) {
    const path = url.pathname || url;
    // Verificar método POST
    if (event.request.method === 'POST') return true;
    // Verificar patrones en la URL
    for (const pattern of PATTERNS_NETWORK_ONLY) {
        if (path.includes(pattern)) return true;
    }
    return false;
}

self.addEventListener('fetch', event => {
    // Determinar tipo de petición
    const url = new URL(event.request.url);

    // 1. Peticiones POST o con patrones de red estrictos -> NetworkOnly
    if (event.request.method === 'POST'
        || url.pathname.includes('.php')
        || url.pathname.includes('/api/')
        || url.pathname.includes('ver_comprobante')
        || url.pathname.includes('/uploads/')
        || url.pathname.includes('logout')) {

        // NetworkOnly: procesar directamente a red, JAMÁS cachear
        event.respondWith(
            fetch(event.request)
                .then(response => {
                    // Incluso si tiene éxito, NO cachear
                    return response;
                })
                .catch(() => {
                    // Si falla la red y es navegación HTML (.php), devolver offline.html
                    if (url.pathname.endsWith('.php') || url.pathname === '/') {
                        return caches.match('./offline.html');
                    }
                    throw error;
                })
        );
        return;
    }

    // 2. Navegaciones HTML (.php) -> Estrategia: NetworkFirst con fallback offline
    if (url.pathname.endsWith('.php') || url.pathname === '/') {
        event.respondWith(
            fetch(event.request)
                .then(response => {
                    // Cachear en respuesta exitosa para futuras navegaciones
                    // Solo cachear respuestas HTML válidas
                    if (response && response.ok && response.headers.get('content-type').includes('text/html')) {
                        const responseClone = response.clone();
                        caches.open(CACHE_NAME).then(cache => {
                            cache.put(event.request, responseClone);
                        });
                    }
                    return response;
                })
                .catch(() => {
                    // Red de fallo: devolver página offline
                    return caches.match('./offline.html');
                })
        );
        return;
    }

    // 3. Rutas de assets (CSS, JS, imágenes, fuentes) -> CacheFirst con update en background
    const assetPattern = /\.(css|js|png|jpg|jpeg|svg|webp|ico|woff2?|ttf|eot)$/i;
    if (assetPattern.test(url.pathname)) {
        event.respondWith(
            caches.match(event.request).then(cachedResponse => {
                if (cachedResponse) {
                    // Actualizar caché en background después de servir el caché
                    fetch(event.request).then(networkResponse => {
                        if (networkResponse && networkResponse.ok) {
                            const responseClone = networkResponse.clone();
                            caches.open(CACHE_NAME).then(cache => {
                                cache.put(event.request, responseClone);
                            });
                        }
                    }).catch(() => {/* silencioso */});
                    return cachedResponse;
                }
                // Si no está en caché, ir a red y cachear
                return fetch(event.request).then(networkResponse => {
                    if (networkResponse && networkResponse.ok) {
                        const responseClone = networkResponse.clone();
                        caches.open(CACHE_NAME).then(cache => {
                            cache.put(event.request, responseClone);
                        });
                    }
                    return networkResponse;
                }).catch(() => {
                    // Fallback para fuentes/imágenes faltantes
                    return caches.match('./offline.html');
                });
            })
        );
        return;
    }

    // 4. Rutas predeterminadas -> Estrategia Stale-while-revalidate
    event.respondWith(
        caches.match(event.request).then(cachedResponse => {
            if (cachedResponse) {
                return cachedResponse;
            }
            return fetch(event.request);
        })
    );
});