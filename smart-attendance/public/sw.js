// Service worker: caches the static app shell (hashed build assets, icons, manifest) and the face models.
// Pages and every attendance request always go to the network, so a scan is never answered from cache.
const CACHE = 'app-shell-v2';
// Face models live in a versioned folder (/models/face/v1/, set in resources/js/face-camera.js): a model change uses a
// new folder, so new URLs, so a cached old model can never be served. Bump this name with the folder to drop the old files.
const MODELS = 'face-models-v1';
const SHELL = ['/manifest.webmanifest', '/icons/icon-192.png', '/icons/icon-512.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(SHELL)));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE && k !== MODELS).map((k) => caches.delete(k))))
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);
    const sameOriginGet = event.request.method === 'GET' && url.origin === self.location.origin;
    const isModel = sameOriginGet && url.pathname.startsWith('/models/face/');
    const isShell = sameOriginGet
        && (url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/') || url.pathname === '/manifest.webmanifest');

    if (!isModel && !isShell) {
        return; // network only: pages, /attendance, POSTs, everything else
    }

    const name = isModel ? MODELS : CACHE;
    event.respondWith(
        caches.match(event.request, { cacheName: name }).then((hit) => hit || fetch(event.request).then((response) => {
            if (response.status === 200) { // never store errors or partial (206) responses
                const copy = response.clone();
                caches.open(name).then((cache) => cache.put(event.request, copy));
            }
            return response;
        }))
    );
});
