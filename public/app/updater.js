// Mise à jour automatique : détecte une nouvelle version déployée et recharge l'application,
// sans qu'il soit nécessaire de la désinstaller.

const meta = document.querySelector('meta[name="app-build"]');
const LOADED = meta ? meta.content : null;

const EVERY = 10 * 60 * 1000;   // contrôle périodique (application visible)
const MIN_GAP = 30 * 1000;      // jamais deux contrôles à moins de 30 secondes d'intervalle
const GUARD_MS = 2 * 60 * 1000; // anti-boucle : un seul rechargement automatique par version et par 2 minutes
const KEY = 'eden.reload';

let lastCheck = 0;
let pending = null; // version détectée mais pas encore appliquée
let banner = null;

/** Jamais de rechargement pendant une saisie, un enregistrement vocal, une fenêtre ouverte ou un écran de création. */
function busy() {
    const el = document.activeElement;
    const typing = !!el && ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName);
    const dialog = !!document.querySelector('.backdrop');
    const recording = !!document.querySelector('.mic-btn.rec');
    const editing = /^#\/(nouvelle|rapport\/|admin\/modeles)/.test(location.hash);

    return typing || dialog || recording || editing;
}

function reloadedRecentlyFor(build) {
    try {
        const saved = JSON.parse(sessionStorage.getItem(KEY) || 'null');

        return !!saved && saved.build === build && Date.now() - saved.at < GUARD_MS;
    } catch {
        return false;
    }
}

function reload(build) {
    try {
        sessionStorage.setItem(KEY, JSON.stringify({ build, at: Date.now() }));
    } catch {
        // stockage indisponible : sans gravité
    }

    location.reload();
}

function showBanner(build) {
    if (banner) return;

    banner = document.createElement('div');
    banner.setAttribute('role', 'status');
    banner.style.cssText = 'position:fixed;left:0;right:0;z-index:55;top:calc(54px + env(safe-area-inset-top));'
        + 'display:flex;gap:10px;align-items:center;justify-content:center;flex-wrap:wrap;'
        + 'padding:8px 12px;background:#1d4ed8;color:#fff;font-size:.9rem;';

    const text = document.createElement('span');

    text.textContent = 'Une nouvelle version de l\'application est disponible.';

    const button = document.createElement('button');

    button.type = 'button';
    button.textContent = 'Mettre à jour';
    button.style.cssText = 'padding:6px 14px;border:0;border-radius:8px;background:#fff;color:#1d4ed8;font-weight:700;cursor:pointer;';
    button.addEventListener('click', () => reload(build));

    banner.append(text, button);
    document.body.append(banner);
}

function apply() {
    if (!pending) return;

    if (!busy() && !reloadedRecentlyFor(pending)) {
        reload(pending);

        return;
    }

    showBanner(pending);
}

async function check(force = false) {
    if (!LOADED) return;
    if (!force && Date.now() - lastCheck < MIN_GAP) return;

    lastCheck = Date.now();

    if (!navigator.onLine) return;

    let build;

    try {
        const res = await fetch(`/version.json?t=${Date.now()}`, { cache: 'no-store', credentials: 'same-origin' });

        if (!res.ok) return;

        build = (await res.json()).build;
    } catch {
        return;
    }

    // Garde aussi le service worker à jour (sans effet s'il n'y a rien de nouveau)
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.getRegistration().then(r => r && r.update()).catch(() => {});
    }

    if (!build || build === LOADED) {
        pending = null;

        return;
    }

    pending = build;
    apply();
}

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') check();
});

window.addEventListener('online', () => check(true));

// Quand l'utilisateur quitte un écran de saisie, la mise à jour en attente peut s'appliquer
window.addEventListener('hashchange', () => {
    if (pending) setTimeout(apply, 600);
});

setInterval(() => {
    if (document.visibilityState === 'visible') check();
}, EVERY);

setTimeout(() => check(true), 4000);

// Utile pour les tests : edenUpdater.check()
window.edenUpdater = { build: LOADED, check: () => check(true) };