// Quand l'utilisateur ouvre une tâche, un événement ou un rapport, les notifications correspondantes
// disparaissent du tiroir du téléphone, comme une conversation ouverte dans une messagerie.

function close(tag) {
    if (!('serviceWorker' in navigator)) return;

    navigator.serviceWorker.ready.then(registration => {
        if (registration.active) registration.active.postMessage({ type: 'close-notifications', tag });
    }).catch(() => {});
}

function sync() {
    const path = (location.hash.slice(1) || '/').split('?')[0];
    let m;

    if ((m = /^\/tache\/(\d+)$/.exec(path))) close(`task-${m[1]}`);
    else if ((m = /^\/evenement\/(\d+)$/.exec(path))) close(`event-${m[1]}`);
    else if ((m = /^\/rapport\/(\d+)$/.exec(path))) close(`report-${m[1]}`);
    else if (path === '/notifications') close('private');
}

window.addEventListener('hashchange', sync);

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') sync();
});

sync();