// public/sw.js

const CACHE_NAME = 'mydigitrans-v1.0-cache';
const ASSETS_TO_CACHE = [
    // 0. Les points d'entrée et liens structurels d'usine
    '/',
    '/manifest.json',

    // 1. L'identité visuelle brute (Logo et Favicon)
    '/img-core/favicon.png',
    '/img-core/logo.png',

    // 2. Les scripts JavaScript structurels globaux (App Shell)
    '/js/admin/app.js',
    '/js/public/app.js',
    '/js/pwa-register.js',

    // 3. Les styles CSS globaux compilés
    '/styles/app.css',

    // 4. Les polices d'icônes et typographies
    'https://cloudflare.com',
];

// 1. ÉTAPE D'INSTALLATION
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(ASSETS_TO_CACHE))
            .then(() => self.skipWaiting())
    );
});

// 2. ÉTAPE D'ACTIVATION : NETTOYAGE DES ANCIENS CACHES PÉRIMÉS
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((cacheNames) => Promise.all(
                cacheNames.map((cache) => {
                    if (cache !== CACHE_NAME) {
                        return caches.delete(cache);
                    }
                })
            ))
            .then(() => self.clients.claim())
    );
});

// 3. DISTRIBUTION DES FLUX (Exclusion des formulaires, auth et admin)
self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);

    if (
        event.request.method !== 'GET' ||
        url.pathname.startsWith('/admin') ||
        url.pathname.startsWith('/login') ||
        url.pathname.startsWith('/logout') ||
        url.pathname.startsWith('/register') ||
        url.pathname.startsWith('/reset-password')
    ) {
        return;
    }

    event.respondWith(
        caches.match(event.request).then((cachedResponse) => {
            return cachedResponse || fetch(event.request);
        })
    );
});
