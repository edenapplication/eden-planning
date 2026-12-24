import { api } from 'api';

export async function registerSW() {
    if (!('serviceWorker' in navigator)) return null;

    try {
        return await navigator.serviceWorker.register('/sw.js');
    } catch {
        return null;
    }
}

export const isStandalone = () =>
    window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

export const isIOS = () => /iphone|ipad|ipod/i.test(navigator.userAgent);

function toUint8(base64) {
    const padded = (base64 + '='.repeat((4 - (base64.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/');

    return Uint8Array.from(atob(padded), c => c.charCodeAt(0));
}

export async function pushStatus() {
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

    if (!supported) {
        return { supported: false, reason: isIOS() && !isStandalone() ? 'ios-install' : 'unsupported', permission: 'default', subscribed: false };
    }

    const registration = await navigator.serviceWorker.getRegistration();
    const subscription = registration ? await registration.pushManager.getSubscription() : null;

    return { supported: true, reason: null, permission: Notification.permission, subscribed: !!subscription };
}

export async function enablePush() {
    const key = (await api.get('/api/notifications/cle-push')).data;

    if (!key.configured) throw new Error('Les notifications ne sont pas configurées côté serveur (clés VAPID).');

    const registration = (await registerSW()) || (await navigator.serviceWorker.ready);
    await navigator.serviceWorker.ready;

    if ((await Notification.requestPermission()) !== 'granted') {
        throw new Error('Permission refusée : autorisez les notifications dans les réglages du navigateur.');
    }

    // On repart d'un abonnement propre (utile si les clés ont changé)
    const existing = await registration.pushManager.getSubscription();

    if (existing) {
        await api.del('/api/notifications/abonnements', { endpoint: existing.endpoint }).catch(() => {});
        await existing.unsubscribe();
    }

    const subscription = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: toUint8(key.public_key),
    });

    await api.post('/api/notifications/abonnements', subscription.toJSON());
}

export async function disablePush() {
    const registration = await navigator.serviceWorker.getRegistration();
    const subscription = registration ? await registration.pushManager.getSubscription() : null;

    if (subscription) {
        await api.del('/api/notifications/abonnements', { endpoint: subscription.endpoint }).catch(() => {});
        await subscription.unsubscribe();
    }
}