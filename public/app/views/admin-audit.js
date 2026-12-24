import { api } from 'api';
import { h, toast, dt, empty } from 'ui';

const FAMILIES = [['all', 'Tout'], ['auth', 'Connexions'], ['admin', 'Administration'], ['event', 'Événements'], ['report', 'Rapports et exports']];

// Conservé quand on quitte puis revient sur la page
const state = { family: 'all', actor: '', action: '', from: '', to: '' };

function lines(meta) {
    if (!meta || typeof meta !== 'object') return [];

    return Object.entries(meta).map(([key, value]) =>
        `${key} : ${typeof value === 'object' && value !== null ? JSON.stringify(value) : value}`.slice(0, 260));
}

export async function render(root, params, ctx) {
    ctx.setTitle('Journal d\'audit', '#/admin');

    const chips = h('div', { class: 'chips' });
    const actor = h('select', {}, h('option', { value: '' }, 'Toutes les personnes'));
    const action = h('select', {}, h('option', { value: '' }, 'Toutes les actions'));
    const from = h('input', { type: 'date' });
    const to = h('input', { type: 'date' });
    const list = h('div', {});
    const more = h('button', { class: 'btn big', type: 'button', hidden: true }, 'Voir plus');
    let page = 1;
    let filled = false;

    from.value = state.from;
    to.value = state.to;

    const drawChips = () => chips.replaceChildren(...FAMILIES.map(([value, label]) => h('button', {
        type: 'button',
        class: `chip${state.family === value ? ' on' : ''}`,
        onclick: () => { state.family = value; state.action = ''; action.value = ''; drawChips(); load(true); },
    }, label)));

    function row(r) {
        const details = lines(r.metadata);

        return h('div', { class: 'card' },
            h('div', { class: 'row between' }, h('strong', {}, r.label), h('span', { class: 'muted small' }, dt(r.created_at))),
            h('div', { class: 'muted small' }, [r.actor ? r.actor.name : 'Système ou visiteur', r.subject, r.ip ? `IP ${r.ip}` : null].filter(Boolean).join(' · ')),
            details.length ? h('div', { class: 'audit-lines small' }, details.map(l => h('div', {}, l))) : null);
    }

    async function load(reset) {
        if (reset) {
            page = 1;
            list.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));
        }

        try {
            const res = await api.get('/api/admin/journal', {
                family: state.family,
                action: state.action || null,
                actor_id: state.actor || null,
                from: state.from || null,
                to: state.to || null,
                page,
            });

            ctx.cached(res.cached);

            if (!filled && res.meta.actors) {
                filled = true;
                res.meta.actors.forEach(a => actor.append(h('option', { value: String(a.id) }, a.name)));
                res.meta.actions.forEach(a => action.append(h('option', { value: a.value }, a.label)));
                actor.value = state.actor;
                action.value = state.action;
            }

            if (reset) list.replaceChildren();
            if (reset && !res.data.length) list.append(empty('Aucune entrée pour ces critères.'));

            res.data.forEach(r => list.append(row(r)));
            more.hidden = res.meta.current_page >= res.meta.last_page;
        } catch (e) {
            if (reset) list.replaceChildren();
            toast(e.message, 'error');
        }
    }

    actor.addEventListener('change', () => { state.actor = actor.value; load(true); });
    action.addEventListener('change', () => { state.action = action.value; load(true); });
    from.addEventListener('change', () => { state.from = from.value; load(true); });
    to.addEventListener('change', () => { state.to = to.value; load(true); });
    more.addEventListener('click', () => { page += 1; load(false); });

    drawChips();

    root.replaceChildren(
        chips,
        h('section', { class: 'card filters form' },
            h('div', { class: 'grid2' },
                h('div', { class: 'field' }, h('label', {}, 'Du'), from),
                h('div', { class: 'field' }, h('label', {}, 'Au (inclus)'), to)),
            h('div', { class: 'field' }, h('label', {}, 'Personne'), actor),
            h('div', { class: 'field' }, h('label', {}, 'Action'), action)),
        list,
        more,
    );

    await load(true);

    return { refresh: () => load(true) };
}