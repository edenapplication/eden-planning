const SHELL = 'eden-shell-v1';
const API_CACHE = 'eden-api';

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys.filter(k => k.startsWith('eden-shell-') && k !== SHELL).map(k => caches.delete(k)));
        await self.clients.claim();
    })());
});

self.addEventListener('message', event => {
    if (event.data && event.data.type === 'clear-api-cache') {
        event.waitUntil(caches.delete(API_CACHE));
    }
});

self.addEventListener('fetch', event => {
    const request = event.request;

    if (request.method !== 'GET') return;

    const url = new URL(request.url);

    if (url.origin !== self.location.origin) return;

    if (url.pathname.startsWith('/api/')) {
        event.respondWith(networkFirst(request, API_CACHE, true));
    } else if (request.mode === 'navigate') {
        event.respondWith(navigation(request, url));
    } else if (url.pathname.startsWith('/app/') || url.pathname.startsWith('/icons/') || url.pathname === '/manifest.webmanifest') {
        event.respondWith(networkFirst(request, SHELL, false));
    }
    // /version.json n'est pas intercepté : il va toujours au serveur
});

/** Enregistre la réponse ; les fichiers de l'interface portent un numéro de version (?v=...) : on supprime les anciennes copies. */
async function remember(cache, request, response) {
    await cache.put(request, response);

    const url = new URL(request.url);

    if (url.search && url.pathname.startsWith('/app/')) {
        const keys = await cache.keys();

        await Promise.all(keys
            .filter(k => {
                const other = new URL(k.url);

                return other.pathname === url.pathname && other.search !== url.search;
            })
            .map(k => cache.delete(k)));
    }
}

// Réseau d'abord ; hors connexion, dernière version enregistrée
async function networkFirst(request, cacheName, markCached) {
    const cache = await caches.open(cacheName);

    try {
        const response = await fetch(request);

        if (response.ok) {
            remember(cache, request, response.clone()).catch(() => {});
        }

        return response;
    } catch (error) {
        const hit = await cache.match(request);

        if (!hit) throw error;
        if (!markCached) return hit;

        const headers = new Headers(hit.headers);
        headers.set('X-From-Cache', '1');

        return new Response(await hit.blob(), { status: hit.status, statusText: hit.statusText, headers });
    }
}

// Seule la coquille de l'application (« / ») est conservée pour le mode hors connexion
async function navigation(request, url) {
    const isShell = url.pathname === '/' || url.pathname === '/notifications';

    try {
        const response = await fetch(request);

        if (isShell && response.ok && !response.redirected) {
            const cache = await caches.open(SHELL);
            cache.put('/', response.clone());
        }

        return response;
    } catch (error) {
        if (isShell) {
            const cache = await caches.open(SHELL);
            const hit = await cache.match('/');

            if (hit) return hit;
        }

        return new Response(
            '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><h1>Hors connexion</h1><p>Reconnectez-vous puis réessayez.</p>',
            { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } },
        );
    }
}

self.addEventListener('push', event => {
    let data = {};

    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { title: 'EDEN Planning', body: event.data ? event.data.text() : '' };
    }

    const options = {
        body: data.body || '',
        tag: data.tag || undefined,
        icon: '/icons/icon-192.png',
        badge: '/icons/icon-192.png',
        data: { url: data.url || '/' },
    };

    // Alertes horaires : la notification reste affichée jusqu'à action, avec vibration
    if (data.alarm) {
        options.requireInteraction = true;
        options.vibrate = [200, 100, 200, 100, 200];
    }

    event.waitUntil((async () => {
        await self.registration.showNotification(data.title || 'EDEN Planning', options);

        // Si l'application est ouverte, elle joue le son d'alerte
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

        windows.forEach(client => client.postMessage({
            type: 'push',
            alarm: !!data.alarm,
            title: data.title || '',
            notification_id: data.notification_id || null,
        }));
    })());
});

self.addEventListener('notificationclick', event => {
    event.notification.close();
    const url = (event.notification.data && event.notification.data.url) || '/';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(windows => {
            for (const client of windows) {
                if ('focus' in client) {
                    return client.focus().then(w => (w && w.navigate ? w.navigate(url) : w));
                }
            }
            return self.clients.openWindow(url);
        })
    );
});