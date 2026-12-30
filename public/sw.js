const SHELL = 'eden-shell-v1';
const API_CACHE = 'eden-api';
const ICON = '/icons/icon-192.png';
const BADGE = '/icons/badge-96.png'; // icône monochrome de la barre d'état (Android)

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys.filter(k => k.startsWith('eden-shell-') && k !== SHELL).map(k => caches.delete(k)));
        await self.clients.claim();
    })());
});

self.addEventListener('message', event => {
    const data = event.data || {};

    if (data.type === 'clear-api-cache') {
        event.waitUntil(caches.delete(API_CACHE));
    } else if (data.type === 'close-notifications') {
        event.waitUntil(closeNotifications(data.tag));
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
    // /version.json et /push/... ne sont pas interceptés : ils vont toujours au serveur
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

// ------------------------------------------------------------------ Notifications push

self.addEventListener('push', event => {
    let data = {};

    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { title: 'EDEN Planning', body: event.data ? event.data.text() : '' };
    }

    // Chaque push doit afficher une notification (obligatoire sur iPhone, sous peine de perdre l'autorisation)
    event.waitUntil(present(data));
});

async function present(data) {
    const generic = !!data.generic;
    const tag = data.group || `n-${data.notification_id || Date.now()}`;

    // Notification déjà affichée pour ce groupe (même tâche, même événement…) : on la complète au lieu d'en empiler une autre
    const shown = await self.registration.getNotifications({ tag });
    const previous = shown.length ? (shown[0].data || {}) : {};

    const count = (previous.count || 0) + 1;
    const readUrls = [...(previous.read_urls || []), data.read_url].filter(Boolean).slice(-20);
    const lines = generic || !data.body ? (previous.lines || []) : [...(previous.lines || []), data.body].slice(-5);
    const important = !!(data.important || previous.important);

    let title;
    let body;

    if (generic) {
        title = 'EDEN Planning';
        body = count > 1 ? `Vous avez ${count} nouvelles notifications.` : 'Vous avez une nouvelle notification.';
    } else if (count > 1) {
        title = `${data.group_title || data.title || 'EDEN Planning'} · ${count} nouveautés`;
        body = lines.join('\n');
    } else {
        title = data.title || 'EDEN Planning';
        body = data.body || '';
    }

    const parsed = data.timestamp ? Date.parse(data.timestamp) : NaN;

    const options = {
        body,
        tag,
        renotify: true, // l'alerte est ré-affichée (bannière, son) à chaque nouveauté du groupe
        icon: ICON,
        badge: BADGE,
        requireInteraction: important,
        timestamp: Number.isNaN(parsed) ? Date.now() : parsed,
        data: {
            url: data.url || '/',
            route: data.route || null,
            read_urls: readUrls,
            count,
            lines,
            important,
        },
    };

    // Application ouverte au premier plan : pas de double sonnerie (l'application joue elle-même ses alarmes)
    if ((await appIsOpen()) && !data.alarm) {
        options.silent = true;
    } else {
        options.vibrate = data.alarm ? [400, 150, 400, 150, 400, 150, 400] : [200, 100, 200];
    }

    if (readUrls.length) {
        options.actions = [
            { action: 'open', title: 'Voir' },
            { action: 'read', title: 'Marquer comme lu' },
        ];
    }

    await self.registration.showNotification(title, options);
    await setBadge(data.badge_count);
    await tellWindows(data);
}

async function appIsOpen() {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

    return windows.some(client => client.visibilityState === 'visible' && client.focused);
}

/** Si l'application est ouverte, elle joue le son d'alerte et rafraîchit son compteur. */
async function tellWindows(data) {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

    windows.forEach(client => client.postMessage({
        type: 'push',
        alarm: !!data.alarm,
        title: data.title || '',
        notification_id: data.notification_id || null,
    }));
}

async function setBadge(count) {
    if (typeof count !== 'number' || !self.navigator) return;

    try {
        if (count > 0 && 'setAppBadge' in self.navigator) await self.navigator.setAppBadge(count);
        else if (count === 0 && 'clearAppBadge' in self.navigator) await self.navigator.clearAppBadge();
    } catch {
        // non pris en charge sur cet appareil : sans gravité
    }
}

async function closeNotifications(tag) {
    const list = await self.registration.getNotifications(tag ? { tag } : {});

    list.forEach(n => n.close());
}

/** Marque les alertes du groupe comme lues (lien signé, sans ouvrir l'application) et met la pastille à jour. */
async function markRead(d) {
    const urls = Array.isArray(d.read_urls) ? d.read_urls : [];
    let unread = null;

    await Promise.all(urls.map(async url => {
        try {
            const res = await fetch(url, { credentials: 'same-origin' });

            if (res.ok) {
                const json = await res.json();

                if (typeof json.unread === 'number') unread = unread === null ? json.unread : Math.min(unread, json.unread);
            }
        } catch {
            // lien expiré ou réseau coupé : l'alerte reste non lue dans l'application
        }
    }));

    if (unread !== null) await setBadge(unread);
}

async function openApp(d) {
    const url = d.url || '/';
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });

    for (const client of windows) {
        try {
            await client.focus();
            // Même page, seul le « # » change : pas de rechargement
            await client.navigate(d.route ? `/${d.route}` : url);

            return;
        } catch {
            // fenêtre non pilotable : on essaie la suivante, puis on en ouvre une
        }
    }

    await self.clients.openWindow(url);
}

self.addEventListener('notificationclick', event => {
    const notification = event.notification;
    const d = notification.data || {};

    notification.close();

    event.waitUntil((async () => {
        // « Marquer comme lu » : sans ouvrir l'application
        if (event.action === 'read') {
            await markRead(d);

            return;
        }

        // « Voir » ou appui sur la notification : on ouvre la bonne page et on marque comme lu
        const reading = markRead(d);

        await openApp(d);
        await reading;
    })());
});