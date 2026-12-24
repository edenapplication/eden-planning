import { api } from 'api';
import { h, taskCard, empty, toast } from 'ui';

// L'état est conservé en revenant depuis le détail d'une tâche
const state = { scope: 'assigned', group: 'active', q: '' };

const SCOPES = [['assigned', 'Mes tâches'], ['requested', 'Confiées'], ['team', 'Équipe'], ['all', 'Toutes']];
const GROUPS = [
    ['active', 'En cours', 'pending_acceptance,scheduled,in_progress,paused,suspended'],
    ['done', 'Terminées', 'completed'],
    ['closed', 'Annulées / expirées', 'cancelled,rejected,expired'],
    ['all', 'Toutes', ''],
];

export async function render(root, params, ctx) {
    ctx.setTitle('Tâches');

    const chips = (items, key, onPick) => h('div', { class: 'chips' }, items.map(([value, label]) => h('button', {
        type: 'button',
        class: `chip${state[key] === value ? ' on' : ''}`,
        onclick: () => { state[key] = value; onPick(); },
    }, label)));

    const search = h('input', { class: 'search', type: 'search', placeholder: 'Rechercher par titre…', value: state.q });
    const controls = h('div', {});
    const list = h('div', {});
    const more = h('button', { type: 'button', class: 'btn big', hidden: true }, 'Voir plus');

    let page = 1;
    let timer;

    function drawControls() {
        controls.replaceChildren(chips(SCOPES, 'scope', () => { drawControls(); load(true); }), chips(GROUPS.map(g => [g[0], g[1]]), 'group', () => { drawControls(); load(true); }));
    }

    async function load(reset) {
        if (reset) {
            page = 1;
            list.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));
        }

        const group = GROUPS.find(g => g[0] === state.group);

        try {
            const res = await api.get('/api/taches', {
                scope: state.scope,
                status: group[2],
                q: state.q,
                sort: state.group === 'active' ? 'due_at' : 'created_at',
                direction: state.group === 'active' ? 'asc' : 'desc',
                page,
                per_page: 20,
            });

            ctx.cached(res.cached);

            if (reset) list.replaceChildren();
            if (reset && !res.data.length) list.append(empty('Aucune tâche.'));

            res.data.forEach(t => list.append(taskCard(t)));
            more.hidden = res.meta.current_page >= res.meta.last_page;
        } catch (e) {
            if (reset) list.replaceChildren();
            toast(e.message, 'error');
        }
    }

    search.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => { state.q = search.value.trim(); load(true); }, 350);
    });

    more.addEventListener('click', () => { page += 1; load(false); });

    drawControls();
    root.replaceChildren(search, controls, list, more);
    await load(true);

    return { refresh: () => load(true), destroy: () => clearTimeout(timer) };
}