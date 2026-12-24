/*
 | The service worker that keeps the till open when the connection is not.
 | #pos.offline_mode
 |
 | ============================ WHY A SERVICE WORKER ============================
 | Without one, a browser with no connection shows its own "you are offline"
 | page and the shop simply stops. A service worker sits between the page and
 | the network: it keeps a copy of the till's HTML, CSS and JS, and serves them
 | from the machine when the network cannot answer. The shopkeeper clicks the
 | same bookmark and the till opens.
 |
 | ⚠️ IT ONLY WORKS OVER HTTPS (or localhost). That is a browser rule, not ours.
 |
 | ============================ WHAT IS CACHED, AND WHAT IS NOT ============================
 | The SHELL is cached: the page's own markup and its built assets. That is
 | what makes the screen appear.
 |
 | ⚠️ SEARCH AND SCAN RESULTS ARE NOT CACHED, and that is deliberate. A cached
 | product search would hand back yesterday's prices with no sign that they are
 | stale, and a till quoting a price the shop no longer charges is worse than a
 | till that says it cannot look that up. The offline cart is built from the
 | catalogue snapshot the page already holds, which was taken while online and
 | is dated on screen.
 |
 | ⚠️ AND NOTHING IS CACHED FOR A POST. A sale is never answered from a cache.
 | If the network cannot take it, the page queues it in IndexedDB and says so.
 */

const VERSION = 'pos-offline-v1';
const SHELL = VERSION + '-shell';

/*
 | Only the till. Not the reports, not the settings, not the admin panel.
 |
 | ⚠️ Caching the whole app would mean a shopkeeper opening "Products" with no
 | connection and seeing a catalogue that is quietly days old, with every
 | figure on it looking exactly as authoritative as a live one. The till is
 | cached because the shop cannot stop selling; everything else can wait.
 */
const TILL_PATHS = ['/app/pos'];

self.addEventListener('install', (event) => {
    // Take over as soon as this version is ready: a half-updated worker
    // serving last week's till is the thing hardest to diagnose.
    self.skipWaiting();

    event.waitUntil(
        caches.open(SHELL).then((cache) => cache.addAll(TILL_PATHS).catch(() => {
            // A failed pre-cache must not stop the worker installing. The
            // first online visit will fill it in.
        })),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) => Promise.all(
                names.filter((name) => name !== SHELL).map((name) => caches.delete(name)),
            ))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // ⚠️ Never a POST. A sale, a hold, a sync — these are not cacheable and
    // must never be answered from one. Let them fail so the page can queue.
    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    if (url.origin !== self.location.origin) {
        return;
    }

    const isTill = TILL_PATHS.some((path) => url.pathname === path || url.pathname.startsWith(path + '/'));
    const isAsset = url.pathname.startsWith('/build/');

    if (! isTill && ! isAsset) {
        return;
    }

    /*
     | Network first, cache as the fallback.
     |
     | ⚠️ This order matters. Cache-first would be faster and would show a
     | shopkeeper a till from last Tuesday without ever saying so — a stale
     | price list that looks completely normal. Going to the network first
     | means the only time they see the cached copy is the time it is the only
     | copy there is.
     */
    event.respondWith(
        fetch(request)
            .then((response) => {
                if (response && response.ok) {
                    const copy = response.clone();
                    caches.open(SHELL).then((cache) => cache.put(request, copy));
                }

                return response;
            })
            .catch(() => caches.match(request).then((cached) => cached || Response.error())),
    );
});
