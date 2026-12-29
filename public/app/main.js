import { api } from 'api';
import { h, icon, setMe, toast } from 'ui';
import { registerSW } from 'push';
import { armUnlock, claim, isAlarmType, playAlarm } from 'alerts';

const root = document.getElementById('view');
const titleEl = document.getElementById('title');
const backEl = document.getElementById('back');
const tabbar = document.getElementById('tabbar');
const offlineEl = document.getElementById('offline');
const adminEl = document.getElementById('admin');

const ADMIN_PERMISSIONS = ['users.manage', 'schedules.manage', 'holidays.manage', 'settings.manage', 'audit.view'];

// [motif, module] — les plus précis d'abord
const routes = [
    [/^\/$/, 'home'],
    [/^\/taches$/, 'tasks'],
    [/^\/tache\/(\d+)$/, 'task'],
    [/^\/notifications$/, 'notifications'],
    [/^\/reglages$/, 'settings'],
    [/^\/agenda$/, 'agenda'],
    [/^\/evenements$/, 'events'],
    [/^\/evenement\/(\d+)$/, 'event'],
    [/^\/statistiques$/, 'stats'],
    [/^\/rapports$/, 'reports'],
    [/^\/rapport\/(\d+)$/, 'report'],
    [/^\/nouvelle$/, 'new-task'],
    [/^\/admin$/, 'admin-home'],
    [/^\/admin\/modeles$/, 'admin-templates'],
    [/^\/admin\/journal$/, 'admin-audit'],
    [/^\/admin\/([a-z-]+)$/, 'admin'],
];

const tabs = [
    { href: '#/', icon: 'home', label: 'Accueil', match: /^\/$/ },
    { href: '#/taches', icon: 'list', label: 'Tâches', match: /^\/tache/ },
    { href: '#/nouvelle', icon: 'mic', label: 'Nouvelle', match: /^\/nouvelle/, fab: true },
    { href: '#/agenda', icon: 'calendar', label: 'Agenda', match: /^\/(agenda|evenement)/ },
    { href: '#/notifications', icon: 'bell', label: 'Alertes', match: /^\/notifications/, badge: true },
];

let routeToken = 0;
let current = null;
let lastRefresh = Date.now();
let alarmSeen = null; // plus grand identifiant déjà vu : évite de rejouer une alarme au chargement

const loadingNode = () => h('div', { class: 'loading' }, 'Chargement…');

const ctx = {
    user: null,
    setTitle(text, back = null) {
        titleEl.textContent = text;
        document.title = `${text} — EDEN Planning`;
        backEl.hidden = !back;

        if (back) backEl.href = back;
    },
    /** Les vues signalent si leurs données viennent du cache (hors connexion). */
    cached(flag) {
        offlineEl.hidden = navigator.onLine && !flag;
    },
    refreshBadge,
};

document.querySelectorAll('[data-icon]').forEach(el => el.append(icon(el.dataset.icon)));

function renderTabs() {
    tabbar.replaceChildren(...tabs.map(t => h('a', { class: `tab${t.fab ? ' fab' : ''}`, href: t.href, dataset: { match: String(t.match) } },
        t.fab ? h('span', { class: 'fab-circle' }, icon(t.icon, 26)) : icon(t.icon),
        h('span', { class: 'lbl' }, t.label),
        t.badge ? h('span', { class: 'count', hidden: true }) : null)));
}

function updateTabs(path) {
    tabbar.querySelectorAll('.tab').forEach((el, i) => el.classList.toggle('active', tabs[i].match.test(path)));
}

async function refreshBadge() {
    try {
        const res = await api.get('/api/notifications', { unread: 1, per_page: 10 });
        const n = res.meta.unread_count;
        const el = tabbar.querySelector('.count');

        if (el) {
            el.hidden = n === 0;
            el.textContent = n > 99 ? '99+' : String(n);
        }

        if ('setAppBadge' in navigator) {
            if (n) navigator.setAppBadge(n).catch(() => {});
            else navigator.clearAppBadge().catch(() => {});
        }

        // Alerte sonore pour les nouvelles alertes horaires
        const maxId = res.data.reduce((m, x) => Math.max(m, x.id), 0);

        if (alarmSeen === null) {
            alarmSeen = maxId;
        } else {
            const fresh = res.data.filter(x => x.id > alarmSeen && isAlarmType(x.type) && claim(x.id));

            alarmSeen = Math.max(alarmSeen, maxId);

            if (fresh.length) {
                playAlarm();
                toast(fresh[0].title, 'info');
            }
        }
    } catch {
        // sans importance
    }
}

function show(node) {
    root.replaceChildren(node);
}

function showError(e) {
    const message = e && e.status === 404 ? 'Élément introuvable ou accès non autorisé.' : (e && e.message) || 'Une erreur est survenue.';

    show(h('div', { class: 'card error' }, h('p', {}, message), h('button', { class: 'btn', onclick: route }, 'Réessayer')));
}

async function route() {
    const token = ++routeToken;
    const path = (location.hash.slice(1) || '/').split('?')[0];

    if (current && current.destroy) current.destroy();
    current = null;

    updateTabs(path);
    ctx.cached(false);

    const found = routes.map(([re, name]) => [re.exec(path), name]).find(([m]) => m);

    if (!found) {
        ctx.setTitle('Page introuvable', '#/');
        show(h('div', { class: 'card' }, 'Cette page n\'existe pas.'));

        return;
    }

    show(loadingNode());

    let module;

    try {
        module = await import(`view/${found[1]}`);
    } catch (err) {
        console.error(`Chargement de l'écran « ${found[1]} » impossible :`, err);

        if (token !== routeToken) return;

        ctx.setTitle('Écran indisponible', '#/');
        show(h('div', { class: 'card error' },
            h('p', {}, 'Cet écran n\'a pas pu être chargé.'),
            h('p', { class: 'muted small' }, `Module « ${found[1]} » : ${err && err.message ? err.message : String(err)}`),
            h('p', { class: 'small' }, 'Pour identifier le fichier en cause, ouvrez /app/check.html'),
            h('div', { class: 'actions' },
                h('button', { class: 'btn', type: 'button', onclick: () => location.reload() }, 'Recharger'),
                h('a', { class: 'btn', href: '/app/check.html' }, 'Contrôler les fichiers'))));

        return;
    }

    if (token !== routeToken) return;

    try {
        // L'indicateur reste affiché tant que l'écran n'a pas dessiné son contenu : jamais de page blanche
        const page = h('div', { class: 'page' }, loadingNode());

        show(page);

        const view = (await module.render(page, found[0].slice(1), ctx)) || null;

        if (token !== routeToken) {
            if (view && view.destroy) view.destroy(); // l'utilisateur a déjà changé d'écran

            return;
        }

        current = view;
        lastRefresh = Date.now();
        window.scrollTo(0, 0);
    } catch (e) {
        if (token === routeToken) showError(e);
    }
}

function launchUrl() {
    const params = new URLSearchParams(location.search);
    const task = Number(params.get('tache'));
    const event = Number(params.get('evenement'));
    const report = Number(params.get('rapport'));

    if (task) {
        history.replaceState(null, '', '/');
        location.hash = `#/tache/${task}`;
    } else if (event) {
        history.replaceState(null, '', '/');
        location.hash = `#/evenement/${event}`;
    } else if (report) {
        history.replaceState(null, '', '/');
        location.hash = `#/rapport/${report}`;
    } else if (location.pathname === '/notifications') {
        history.replaceState(null, '', '/');
        location.hash = '#/notifications';
    }
}

async function boot() {
    registerSW();
    armUnlock();

    window.addEventListener('beforeinstallprompt', e => {
        e.preventDefault();
        window.__installPrompt = e;
    });

    // Le service worker prévient la page ouverte quand une notification push arrive
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.addEventListener('message', e => {
            const data = e.data || {};

            if (data.type !== 'push') return;

            if (data.alarm && document.visibilityState === 'visible' && claim(data.notification_id)) {
                playAlarm();

                if (data.title) toast(data.title, 'info');
            }

            refreshBadge();
        });
    }

    launchUrl();

    try {
        ctx.user = (await api.get('/api/moi')).data;
    } catch (e) {
        showError(e);

        return;
    }

    if (ctx.user.must_change_password) {
        location.href = '/mot-de-passe';

        return;
    }

    setMe(ctx.user.id);
    adminEl.hidden = !ctx.user.permissions.some(p => ADMIN_PERMISSIONS.includes(p));
    renderTabs();

    window.addEventListener('hashchange', route);
    window.addEventListener('online', () => { ctx.cached(false); if (current && current.refresh) current.refresh(); refreshBadge(); });
    window.addEventListener('offline', () => ctx.cached(true));

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible') return;

        refreshBadge();

        if (current && current.refresh && Date.now() - lastRefresh > 20000) {
            lastRefresh = Date.now();
            current.refresh();
        }
    });

    await route();
    refreshBadge();
    setInterval(refreshBadge, 45000);
}

boot();