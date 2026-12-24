import { api } from 'api';
import { h, icon, taskCard, dt, empty } from 'ui';
import { eventCard } from 'view/events';

export async function render(root, params, ctx) {
    ctx.setTitle('Accueil');

    async function load() {
        // Les événements ne bloquent jamais l'accueil : en cas d'erreur, on les ignore
        const [res, inv, up] = await Promise.all([
            api.get('/api/accueil'),
            api.get('/api/evenements', { scope: 'invitations', per_page: 5 }).catch(() => null),
            api.get('/api/evenements', { scope: 'upcoming', per_page: 6 }).catch(() => null),
        ]);

        const d = res.data;
        const c = d.counts;
        const invitations = inv ? inv.data : [];
        const invitedIds = new Set(invitations.map(e => e.id));
        const upcoming = (up ? up.data : []).filter(e => !invitedIds.has(e.id)).slice(0, 3);

        ctx.cached(res.cached);
        ctx.refreshBadge();

        const tile = (n, label, alert = false) => h('div', { class: `tile${alert && n ? ' alert' : ''}` }, h('b', {}, n), h('span', {}, label));

        const section = (title, items, build) => (items.length ? [h('h3', {}, title), items.map(build)] : []);

        const nothing = ![d.in_progress, d.to_accept, d.upcoming, d.to_evaluate, d.transfers, d.extensions, invitations, upcoming].some(a => a.length);

        root.replaceChildren(
            h('p', { class: 'greeting' }, `Bonjour ${ctx.user.name.split(' ')[0]}`),
            h('a', { class: 'btn primary big', href: '#/nouvelle' }, icon('mic'), 'Dicter ou créer une tâche'),
            h('div', { class: 'tiles' },
                tile(c.to_accept, 'À accepter'),
                tile(c.overdue, 'En retard', true),
                tile(c.to_evaluate, 'À évaluer'),
                tile(c.requests, 'Demandes')),
            nothing ? empty('Rien à signaler pour le moment.') : null,
            section('En cours', d.in_progress, taskCard),
            section('À accepter', d.to_accept, taskCard),
            section('Invitations en attente', invitations, eventCard),
            section('Demandes à traiter', [
                ...d.transfers.map(r => ({ kind: 'transfer', r })),
                ...d.extensions.map(r => ({ kind: 'extension', r })),
            ], ({ kind, r }) => h('a', { class: 'card', href: `#/tache/${r.task.id}` },
                h('strong', {}, kind === 'transfer' ? 'Demande de transfert' : 'Demande de prolongation'),
                h('div', { class: 'small' }, r.task.title),
                h('div', { class: 'muted small' }, kind === 'transfer'
                    ? `${r.from.name} → ${r.to.name} · ${r.reason}`
                    : `${r.requested_by.name} : ${dt(r.previous_due_at)} → ${dt(r.proposed_due_at)} · ${r.reason}`))),
            section('À faire prochainement', d.upcoming, taskCard),
            section('Prochains événements', upcoming, eventCard),
            section('Terminées, à évaluer', d.to_evaluate, taskCard),
        );
    }

    await load();

    return { refresh: () => load().catch(() => {}) };
}