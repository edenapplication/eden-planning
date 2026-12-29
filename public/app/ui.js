import { ApiError } from 'api';
import { countdown } from 'countdown';

export const TZ = 'Africa/Douala';

let meId = null;
export const setMe = id => { meId = id; };

// ---------------------------------------------------------------- DOM

export function h(tag, props = {}, ...children) {
    const el = document.createElement(tag);
    let pendingValue;

    for (const [key, value] of Object.entries(props || {})) {
        if (value === null || value === undefined || value === false) continue;

        if (key === 'class') el.className = value;
        else if (key === 'value') pendingValue = value;
        else if (key === 'checked' || key === 'disabled' || key === 'selected' || key === 'hidden' || key === 'required') el[key] = !!value;
        else if (key.startsWith('on') && typeof value === 'function') el.addEventListener(key.slice(2).toLowerCase(), value);
        else el.setAttribute(key, value === true ? '' : value);
    }

    // Les chaînes sont toujours insérées comme texte (jamais comme HTML)
    for (const child of children.flat(Infinity)) {
        if (child === null || child === undefined || child === false) continue;
        el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }

    if (pendingValue !== undefined) el.value = pendingValue;

    return el;
}

const ICONS = {
    home: '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
    list: '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>',
    mic: '<rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 11a7 7 0 0014 0M12 18v4"/>',
    calendar: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    bell: '<path d="M18 16V11a6 6 0 10-12 0v5l-2 2h16z"/><path d="M10 21h4"/>',
    sliders: '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
    back: '<path d="M15 5l-7 7 7 7"/>',
};

export function icon(name, size = 22) {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', size);
    svg.setAttribute('height', size);
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.innerHTML = ICONS[name] || ''; // chaînes statiques internes uniquement

    return svg;
}

// ---------------------------------------------------------------- Dates

const fmt = opts => new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, ...opts });
const F_DT = fmt({ weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const F_D = fmt({ weekday: 'short', day: 'numeric', month: 'short' });
const F_T = fmt({ hour: '2-digit', minute: '2-digit' });

export const dt = iso => (iso ? F_DT.format(new Date(iso)) : '');

export function when(t) {
    if (t.planning_mode === 'fixed_slot' && t.planned_start_at) {
        const s = new Date(t.planned_start_at);
        const e = new Date(t.planned_end_at);

        return F_D.format(s) === F_D.format(e)
            ? `${F_D.format(s)}, ${F_T.format(s)} – ${F_T.format(e)}`
            : `${dt(t.planned_start_at)} → ${dt(t.planned_end_at)}`;
    }

    return t.due_at ? `Avant ${dt(t.due_at)}` : '';
}

/** ISO (UTC) → valeur d'un champ datetime-local, en heure de Douala. */
export function toInput(iso) {
    if (!iso) return '';

    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-CA', {
            timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit',
            hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
        }).formatToParts(new Date(iso)).map(p => [p.type, p.value]),
    );

    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
}

/** Valeur datetime-local → texte que le serveur interprète en heure de Douala. */
export const fromInput = value => (value ? value.replace('T', ' ') : null);

export function fmtMinutes(m) {
    if (!m && m !== 0) return '';
    if (m < 60) return `${m} min`;

    const hours = Math.floor(m / 60);
    const rest = m % 60;

    return rest ? `${hours} h ${rest} min` : `${hours} h`;
}

export const slotMinutes = t =>
    t.planned_start_at && t.planned_end_at
        ? Math.round((new Date(t.planned_end_at) - new Date(t.planned_start_at)) / 60000)
        : null;

// ---------------------------------------------------------------- Libellés

export const RATINGS = [
    ['excellent', 'Excellent'], ['good', 'Bien'], ['fairly_good', 'Assez bien'],
    ['average', 'Moyen'], ['insufficient', 'Insuffisant'],
];
export const PRIORITIES = [['low', 'Basse'], ['normal', 'Normale'], ['high', 'Haute'], ['urgent', 'Urgente']];

export const badge = status => h('span', { class: `badge st-${status.value}` }, status.label);

export function taskCard(t) {
    const other = t.assignee && t.assignee.id === meId ? t.requester : t.assignee;
    const label = t.is_personal ? 'Personnelle' : (other ? `${t.assignee && t.assignee.id === meId ? 'De' : 'Pour'} ${other.name}` : '');
    const timer = countdown(t);

    return h('a', { class: `card task pr-${t.priority.value}`, href: `#/tache/${t.id}` },
        h('div', { class: 'row between' }, h('span', { class: 'title' }, t.title), badge(t.status)),
        h('div', { class: 'muted small' }, [when(t), label].filter(Boolean).join(' · ')),
        timer ? h('div', { class: 'cd-row' }, timer) : null,
        t.is_priority ? h('span', { class: 'tag priority' }, 'Priorité') : null,
        t.visibility.value === 'confidential' ? h('span', { class: 'tag' }, 'Confidentielle') : null,
        t.priority.value === 'urgent' || t.priority.value === 'high' ? h('span', { class: `tag pr-${t.priority.value}` }, t.priority.label) : null,
    );
}

export const empty = text => h('div', { class: 'empty' }, text);

// ---------------------------------------------------------------- Messages

export function toast(message, kind = 'info') {
    const root = document.getElementById('toasts');
    const el = h('div', { class: `toast ${kind}` }, message);

    root.append(el);
    setTimeout(() => el.remove(), kind === 'error' ? 6000 : 3500);
}

// ---------------------------------------------------------------- Fenêtre du bas

export function sheet(title, body, onDismiss) {
    const panel = h('div', { class: 'sheet', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
        h('div', { class: 'sheet-head' }, h('strong', {}, title)), body);
    const backdrop = h('div', { class: 'backdrop' }, panel);
    let closed = false;

    const key = e => { if (e.key === 'Escape') close(true); };

    function close(dismissed = false) {
        if (closed) return;

        closed = true;
        backdrop.remove();
        document.removeEventListener('keydown', key);

        if (dismissed && onDismiss) onDismiss();
    }

    backdrop.addEventListener('click', e => { if (e.target === backdrop) close(true); });
    document.addEventListener('keydown', key);
    document.body.append(backdrop);
    panel.querySelector('input, select, textarea, button')?.focus();

    return close;
}

function field(f) {
    const id = `f_${f.name}_${Math.random().toString(36).slice(2, 7)}`;
    const value = f.value ?? '';
    let input;
    let get;

    switch (f.type) {
        case 'textarea':
            input = h('textarea', { id, rows: f.rows || 3, placeholder: f.placeholder, required: f.required, maxlength: f.maxlength });
            input.value = value;
            get = () => input.value.trim() || null;
            break;
        case 'select':
            input = h('select', { id, required: f.required },
                h('option', { value: '' }, f.placeholder || 'Choisir…'),
                (f.options || []).map(o => h('option', { value: String(o.value) }, o.label)));
            input.value = String(value);
            get = () => input.value || null;
            break;
        case 'datetime':
            input = h('input', { id, type: 'datetime-local', required: f.required });
            input.value = value;
            get = () => input.value || null;
            break;
        case 'number':
            input = h('input', { id, type: 'number', min: f.min, max: f.max, step: f.step || 1, required: f.required, inputmode: 'numeric' });
            input.value = value;
            get = () => (input.value === '' ? null : Number(input.value));
            break;
        case 'checkboxes': {
            const selected = (f.value || []).map(String);
            const boxes = (f.options || []).map(o => h('label', { class: 'check' },
                h('input', { type: 'checkbox', value: String(o.value), checked: selected.includes(String(o.value)) }), o.label));

            input = h('div', { class: 'checks' }, boxes);
            get = () => boxes.map(b => b.querySelector('input')).filter(i => i.checked).map(i => i.value);
            break;
        }
        default:
            input = h('input', { id, type: 'text', placeholder: f.placeholder, required: f.required, maxlength: f.maxlength });
            input.value = value;
            get = () => input.value.trim() || null;
    }

    const el = h('div', { class: 'field' },
        f.label ? h('label', { for: id }, f.label + (f.required ? ' *' : '')) : null,
        input,
        f.help ? h('div', { class: 'muted small' }, f.help) : null);

    return { el, get };
}

/** Formulaire en fenêtre du bas. Retourne un objet {champ: valeur}, ou null si annulé. */
export function askForm({ title, intro, fields, submit = 'Valider', cancel = 'Annuler', danger = false }) {
    return new Promise(resolve => {
        const built = fields.map(field);
        let close;

        const form = h('form', { class: 'form', novalidate: true },
            intro ? h('p', { class: 'muted pre' }, intro) : null,
            built.map(b => b.el),
            h('div', { class: 'actions' },
                h('button', { type: 'button', class: 'btn', onclick: () => { close(); resolve(null); } }, cancel),
                h('button', { type: 'submit', class: `btn ${danger ? 'danger' : 'primary'}` }, submit)));

        form.removeAttribute('novalidate');
        form.addEventListener('submit', e => {
            e.preventDefault();

            if (!form.reportValidity()) return;

            const out = {};
            fields.forEach((f, i) => { out[f.name] = built[i].get(); });
            close();
            resolve(out);
        });

        close = sheet(title, form, () => resolve(null));
    });
}

export function confirmDialog({ title, message, confirm = 'Confirmer', cancel = 'Annuler', danger = false }) {
    return new Promise(resolve => {
        let close;
        const body = h('div', { class: 'form' },
            h('p', { class: 'pre' }, message),
            h('div', { class: 'actions' },
                h('button', { type: 'button', class: 'btn', onclick: () => { close(); resolve(false); } }, cancel),
                h('button', { type: 'button', class: `btn ${danger ? 'danger' : 'primary'}`, onclick: () => { close(); resolve(true); } }, confirm)));

        close = sheet(title, body, () => resolve(false));
    });
}

// ---------------------------------------------------------------- Règles de planning

const hm = iso => F_T.format(new Date(iso));

function planningText(context = {}) {
    const lines = [];
    const range = i => `${dt(i.starts_at)} → ${dt(i.ends_at)}`;
    const name = context.assignee && context.assignee.name;

    (context.task_conflicts || []).forEach(c => {
        const who = name ? `${name} est occupé(e) sur ce créneau` : 'Ce créneau est déjà occupé';
        const what = c.title
            ? `tâche « ${c.title} », de ${hm(c.starts_at)} à ${hm(c.ends_at)}`
            : `de ${hm(c.starts_at)} à ${hm(c.ends_at)}`;

        lines.push(`• ${who} (${what})`);
    });

    (context.event_conflicts || []).forEach(c => lines.push(`• Chevauche un événement (${range(c)})`));
    (context.absences || []).forEach(a => lines.push(`• ${a.label} (${range(a)})`));
    (context.warnings || []).forEach(w => lines.push(`• ${w.message}`));

    return lines.join('\n') || 'Ce créneau appelle une confirmation.';
}

/**
 * Exécute une action de planning ; si le serveur demande une confirmation (avertissements)
 * ou signale un conflit, l'utilisateur décide et l'action est relancée.
 * `run` reçoit les options à fusionner dans la requête. Retourne null si l'utilisateur renonce.
 */
export async function withPlanning(run) {
    let options = {};

    for (let attempt = 0; attempt < 3; attempt++) {
        try {
            return await run(options);
        } catch (e) {
            if (!(e instanceof ApiError)) throw e;

            if (e.code === 'planning_warnings') {
                const ok = await confirmDialog({
                    title: 'Confirmation nécessaire',
                    message: planningText(e.context),
                    confirm: 'Confirmer malgré tout',
                });

                if (!ok) return null;
                options = { ...options, acknowledge_warnings: true };
                continue;
            }

            if (e.code === 'planning_conflict') {
                const canForce = e.context ? e.context.can_force : undefined;
                const name = e.context && e.context.assignee ? e.context.assignee.name : 'l\'exécutant';

                // Pas de droit de forcer : l'assignation est bloquée, avec des pistes
                if (canForce === false) {
                    await confirmDialog({
                        title: 'Assignation impossible',
                        message: `${planningText(e.context)}\n\nSeul un supérieur hiérarchique peut passer outre ce conflit. Choisissez un autre créneau ou un autre exécutant.`,
                        confirm: 'Compris',
                        cancel: 'Fermer',
                    });

                    return null;
                }

                const ok = await confirmDialog({
                    title: 'Conflit de planning',
                    message: canForce === true
                        ? `${planningText(e.context)}\n\nEn forçant l'assignation, la nouvelle tâche passera avant l'autre dans la liste de ${name}.`
                        : `${planningText(e.context)}\n\nSeul un supérieur hiérarchique peut forcer l'insertion.`,
                    confirm: 'Forcer l\'assignation',
                    danger: true,
                });

                if (!ok) return null;
                options = { ...options, force: true, acknowledge_warnings: true };
                continue;
            }

            throw e;
        }
    }

    return null;
}

export async function busy(button, work) {
    button.disabled = true;

    try {
        return await work();
    } finally {
        button.disabled = false;
    }
}