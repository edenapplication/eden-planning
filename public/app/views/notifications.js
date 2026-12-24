import { api } from 'api';
import { h, dt, empty, toast } from 'ui';

let unreadOnly = false;

export async function render(root, params, ctx) {
    ctx.setTitle('Alertes');

    const list = h('div', {});
    const more = h('button', { type: 'button', class: 'btn big', hidden: true }, 'Voir plus');
    let page = 1;

    const toggle = h('button', { type: 'button', class: 'chip' }, 'Non lues seulement');
    const markAll = h('button', { type: 'button', class: 'chip' }, 'Tout marquer comme lu');

    const syncToggle = () => toggle.classList.toggle('on', unreadOnly);

    async function load(reset) {
        if (reset) {
            page = 1;
            list.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));
        }

        try {
            const res = await api.get('/api/notifications', { unread: unreadOnly ? 1 : null, page, per_page: 20 });

            ctx.cached(res.cached);

            if (reset) list.replaceChildren();
            if (reset && !res.data.length) list.append(empty(unreadOnly ? 'Aucune alerte non lue.' : 'Aucune alerte.'));

            res.data.forEach(n => list.append(item(n)));
            more.hidden = res.meta.current_page >= res.meta.last_page;
            ctx.refreshBadge();
        } catch (e) {
            if (reset) list.replaceChildren();
            toast(e.message, 'error');
        }
    }

    function item(n) {
        const reportId = n.data && n.data.report_id;
        const href = n.task_id ? `#/tache/${n.task_id}`
            : n.event_id ? `#/evenement/${n.event_id}`
                : reportId ? `#/rapport/${reportId}`
                    : '#/notifications';

        const el = h('a', { class: `card notif${n.read ? '' : ' unread'}`, href },
            h('strong', {}, n.title),
            n.body ? h('div', { class: 'small' }, n.body) : null,
            h('div', { class: 'muted small' }, `${n.type_label} · ${dt(n.created_at)}`));

        el.addEventListener('click', () => {
            if (!n.read) {
                api.post(`/api/notifications/${n.id}/lue`).then(() => ctx.refreshBadge()).catch(() => {});
                el.classList.remove('unread');
                n.read = true;
            }
        });

        return el;
    }

    toggle.addEventListener('click', () => { unreadOnly = !unreadOnly; syncToggle(); load(true); });
    markAll.addEventListener('click', async () => {
        try {
            await api.post('/api/notifications/lues');
            await load(true);
        } catch (e) {
            toast(e.message, 'error');
        }
    });
    more.addEventListener('click', () => { page += 1; load(false); });

    syncToggle();
    root.replaceChildren(h('div', { class: 'chips' }, toggle, markAll), list, more);
    await load(true);

    return { refresh: () => load(true) };
}