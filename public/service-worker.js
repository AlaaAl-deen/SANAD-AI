const CACHE_NAME = 'sanad-public-v2';
const STATIC_ASSETS = [
    '/manifest.webmanifest',
    '/icons/sanad-192.png',
    '/icons/sanad-512.png',
    '/icons/sanad-192.svg',
    '/icons/sanad-512.svg',
];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) =>
            Promise.all(keys.filter((key) => key.startsWith('sanad-public-') && key !== CACHE_NAME).map((key) => caches.delete(key))),
        ),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    const publicAsset = url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/');

    if (request.method !== 'GET' || url.origin !== self.location.origin || request.mode === 'navigate' || !publicAsset) return;
    if (!['style', 'script', 'font', 'image'].includes(request.destination)) return;

    event.respondWith(
        caches.match(request).then((cached) => {
            if (cached) return cached;

            return fetch(request).then((response) => {
                if (!response.ok || response.type !== 'basic') return response;

                caches.open(CACHE_NAME).then((cache) => cache.put(request, response.clone()));
                return response;
            });
        }),
    );
});
