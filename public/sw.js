// public/sw.js (pour installer le site sur mobile web mobile pwa)

//Modification ce 17 decembre 2026 à 15h10

const CACHE_NAME = 'mydigitrans-v1.0-cache';

const ASSETS_TO_CACHE = [
    '/manifest.json',
    '/img-core/favicon.png',
    '/img-core/logo.png',
    '/js/admin/app.js',
    '/js/public/app.js',
    '/js/pwa-register.js',
    '/styles/app.css',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(ASSETS_TO_CACHE))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((cacheNames) => Promise.all(
                cacheNames.map((cache) => cache !== CACHE_NAME ? caches.delete(cache) : null)
            ))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);

    // Ignorer toute requête externe (CORS), toute navigation HTML, et les routes auth/admin
    if (
        url.origin !== self.location.origin ||
        event.request.method !== 'GET' ||
        event.request.mode === 'navigate' ||
        url.pathname.startsWith('/admin') ||
        url.pathname.startsWith('/login') ||
        url.pathname.startsWith('/logout') ||
        url.pathname.startsWith('/register') ||
        url.pathname.startsWith('/reset-password')
    ) {
        return;
    }

    event.respondWith(
        caches.match(event.request).then((cachedResponse) => cachedResponse || fetch(event.request))
    );
});
