// Indicateurs de chargement et anti double-soumission.
//  - barre de progression globale dès qu'une requête est en cours (visible au moins 300 ms) ;
//  - pendant un envoi (POST, PUT, PATCH, DELETE) : boutons et formulaires bloqués, bouton cliqué avec une roue ;
//  - tout est toujours relâché à la fin de la requête, qu'elle réussisse ou échoue.

const MIN_VISIBLE = 300;     // la barre reste affichée au moins 300 ms
const STUCK_AFTER = 330000;  // garde-fou : sans aucun changement pendant 5 min 30 s, tout est relâché

const CONTROLS = 'button, a.btn, .btn, .chip, input[type="submit"], input[type="button"], [role="button"]';
const EXEMPT = '.tabbar, .topbar, [data-allow-busy]'; // la navigation reste toujours possible

let active = 0;       // requêtes en cours
let saving = 0;       // requêtes d'écriture en cours
let visible = false;
let shownAt = 0;
let lastChange = Date.now();
let hideTimer = null;
let bar = null;
let lastClick = null;
let marked = null;

function ensureBar() {
    if (bar) return bar;

    bar = document.createElement('div');
    bar.className = 'progress';
    bar.setAttribute('role', 'progressbar');
    bar.setAttribute('aria-label', 'Chargement en cours');
    bar.setAttribute('aria-hidden', 'true');
    bar.append(document.createElement('i'));
    document.body.append(bar);

    return bar;
}

function show() {
    ensureBar().classList.add('on');
    visible = true;
    shownAt = Date.now();
}

function hide() {
    hideTimer = null;

    if (bar) bar.classList.remove('on');

    visible = false;
}

function sync() {
    document.body.classList.toggle('is-saving', saving > 0);

    if (saving === 0 && marked) {
        marked.classList.remove('is-loading');
        marked.removeAttribute('aria-busy');
        marked = null;
    }

    if (active > 0) {
        if (hideTimer) {
            clearTimeout(hideTimer);
            hideTimer = null;
        }

        if (!visible) show();
    } else if (visible && !hideTimer) {
        hideTimer = setTimeout(hide, Math.max(0, MIN_VISIBLE - (Date.now() - shownAt)));
    }
}

/**
 * Signale le début d'une requête. Retourne la fonction à appeler à la fin (réussite ou échec).
 * @param {boolean} mutating  true pour une écriture (bloque les boutons pendant l'envoi)
 */
export function begin(mutating = false) {
    active += 1;
    lastChange = Date.now();

    if (mutating) {
        saving += 1;

        // Le bouton cliqué à l'instant affiche une roue
        if (!marked && lastClick && Date.now() - lastClick.at < 1000 && lastClick.el.isConnected) {
            marked = lastClick.el;
            marked.classList.add('is-loading');
            marked.setAttribute('aria-busy', 'true');
        }
    }

    sync();

    let ended = false;

    return function end() {
        if (ended) return;

        ended = true;
        active = Math.max(0, active - 1);

        if (mutating) saving = Math.max(0, saving - 1);

        lastChange = Date.now();
        sync();
    };
}

// Pendant un envoi, tout clic sur un bouton est ignoré (y compris celui déclenché par la touche Entrée dans un formulaire)
document.addEventListener('click', e => {
    const el = e.target && e.target.closest ? e.target.closest(CONTROLS) : null;

    if (!el || el.closest(EXEMPT)) return;

    if (saving > 0) {
        e.preventDefault();
        e.stopImmediatePropagation();

        return;
    }

    lastClick = { el, at: Date.now() };
}, true);

document.addEventListener('submit', e => {
    if (saving > 0) {
        e.preventDefault();
        e.stopImmediatePropagation();
    }
}, true);

// Garde-fou : si une requête ne s'est jamais terminée, on relâche tout
setInterval(() => {
    if ((active > 0 || saving > 0) && Date.now() - lastChange > STUCK_AFTER) {
        active = 0;
        saving = 0;
        sync();
    }
}, 15000);