<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Notifications — EDEN Planning</title>
</head>
<body>
    <h1>Notifications</h1>
    <p>Utilisez http://127.0.0.1:8000 ou HTTPS : les notifications push l'exigent.</p>

    <button id="enable" type="button">Activer sur cet appareil</button>
    <button id="test" type="button">Envoyer une notification de test</button>
    <button id="readAll" type="button">Tout marquer comme lu</button>
    <p id="state"></p>

    <h2>Non lues : <span id="unread">0</span></h2>
    <ul id="list"></ul>

    <script>
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        const state = document.getElementById('state');
        const list = document.getElementById('list');
        const unread = document.getElementById('unread');

        const api = (method, url, body) => fetch(url, {
            method,
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: body ? JSON.stringify(body) : undefined,
        }).then(async r => {
            const json = await r.json().catch(() => ({}));
            if (!r.ok) throw json;
            return json;
        });

        function toUint8(base64) {
            const padded = (base64 + '='.repeat((4 - base64.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/');
            return Uint8Array.from(atob(padded), c => c.charCodeAt(0));
        }

        async function load() {
            const res = await api('GET', '/api/notifications');
            unread.textContent = res.meta.unread_count;
            list.innerHTML = '';
            res.data.forEach(n => {
                const li = document.createElement('li');
                li.textContent = (n.read ? '' : '● ') + n.title + (n.body ? ' — ' + n.body : '');
                li.style.cursor = 'pointer';
                li.onclick = async () => { await api('POST', '/api/notifications/' + n.id + '/lue'); load(); };
                list.appendChild(li);
            });
        }

        document.getElementById('enable').onclick = async () => {
            try {
                if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
                    throw { message: 'Ce navigateur ne gère pas les notifications push.' };
                }
                const key = await api('GET', '/api/notifications/cle-push');
                if (!key.data.configured) throw { message: 'Les clés VAPID sont absentes côté serveur.' };

                const registration = await navigator.serviceWorker.register('/sw.js');
                await navigator.serviceWorker.ready;

                if (await Notification.requestPermission() !== 'granted') throw { message: 'Permission refusée.' };

                // On repart d'un abonnement propre (utile si les clés ont changé)
                const existing = await registration.pushManager.getSubscription();
                if (existing) {
                    await api('DELETE', '/api/notifications/abonnements', { endpoint: existing.endpoint }).catch(() => {});
                    await existing.unsubscribe();
                }

                const subscription = await registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: toUint8(key.data.public_key),
                });
                await api('POST', '/api/notifications/abonnements', subscription.toJSON());
                state.textContent = 'Notifications activées sur cet appareil.';
            } catch (e) {
                state.textContent = e.message || JSON.stringify(e);
            }
        };

        document.getElementById('test').onclick = async () => {
            try { await api('POST', '/api/notifications/test'); state.textContent = 'Test envoyé.'; setTimeout(load, 1500); }
            catch (e) { state.textContent = e.message || JSON.stringify(e); }
        };

        document.getElementById('readAll').onclick = async () => { await api('POST', '/api/notifications/lues'); load(); };

        load();
        setInterval(load, 15000);
    </script>
</body>
</html>