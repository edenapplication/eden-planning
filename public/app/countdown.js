// Décompte du temps restant ou de retard, mis à jour chaque minute sans recharger la page.

const CLOSED = new Set(['completed', 'cancelled', 'rejected', 'expired']);
const SOON_MINUTES = 120; // moins de 2 h restantes : mise en garde

const WHEN = new Intl.DateTimeFormat('fr-FR', {
    timeZone: 'Africa/Douala', weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
});

const pad = n => String(n).padStart(2, '0');

function span(total) {
    const days = Math.floor(total / 1440);
    const hours = Math.floor((total % 1440) / 60);
    const minutes = total % 60;

    if (days > 0) return `${days}j ${pad(hours)}h ${pad(minutes)}min`;
    if (hours > 0) return `${hours}h ${pad(minutes)}min`;

    return `${minutes}min`;
}

/** Calcule le texte et le niveau (ok, soon, late) pour une échéance donnée (ISO). */
export function describe(dueIso, now = Date.now()) {
    const diff = new Date(dueIso).getTime() - now;

    if (diff > 0) {
        const minutes = Math.ceil(diff / 60000);

        return { late: false, minutes, level: minutes <= SOON_MINUTES ? 'soon' : 'ok', text: `${span(minutes)} restant` };
    }

    const minutes = Math.floor(-diff / 60000);

    return { late: true, minutes, level: 'late', text: `+ ${span(minutes)} de retard` };
}

function paint(el) {
    const due = el.dataset.due;

    if (!due) return;

    const d = describe(due);

    el.textContent = d.text;
    el.className = `countdown cd-${d.level}${el.dataset.size === 'big' ? ' big' : ''}`;
    el.title = `Échéance : ${WHEN.format(new Date(due))}`;
}

/** Élément de décompte pour une tâche ouverte ; null si la tâche est close ou sans échéance. */
export function countdown(task, { big = false } = {}) {
    if (!task || !task.due_at || !task.status || CLOSED.has(task.status.value)) return null;

    const el = document.createElement('span');

    el.dataset.due = task.due_at;

    if (big) el.dataset.size = 'big';

    paint(el);

    return el;
}

// Un seul minuteur pour tous les décomptes affichés, calé sur le début de chaque minute
function tickAll() {
    document.querySelectorAll('.countdown[data-due]').forEach(paint);
}

function loop() {
    tickAll();
    setTimeout(loop, 60000 - (Date.now() % 60000) + 150);
}

setTimeout(loop, 60000 - (Date.now() % 60000) + 150);

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') tickAll();
});