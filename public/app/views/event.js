import { api } from 'api';
import { h, toast, askForm, dt } from 'ui';
import { eventWhen, responseBadge, openEventForm } from 'view/events';

export async function render(root, params, ctx) {
    const id = Number(params[0]);
    const base = `/api/evenements/${id}`;
    let ev = null;

    ctx.setTitle('Événement', '#/evenements');

    async function load() {
        const res = await api.get(base);

        ev = res.data;
        ctx.cached(res.cached);
        draw();
    }

    async function run(message, work) {
        try {
            const res = await work();

            if (!res) return; // annulé par l'utilisateur

            if (res.data) ev = res.data;

            draw();

            if (message) toast(message, 'success');
        } catch (e) {
            toast(e.message || 'Une erreur est survenue.', 'error');
        }
    }

    const respond = accept => run(accept ? 'Présence confirmée' : 'Absence enregistrée', async () => {
        if (accept) return api.post(`${base}/reponse`, { accept: true });

        const f = await askForm({
            title: 'Décliner l\'invitation',
            fields: [{ name: 'reason', label: 'Motif', type: 'textarea', required: true, maxlength: 1000 }],
            submit: 'Décliner',
            danger: true,
        });

        return f ? api.post(`${base}/reponse`, { accept: false, reason: f.reason }) : null;
    });

    const edit = () => run('Événement modifié', async () => {
        const updated = await openEventForm(ev);

        return updated ? { data: updated } : null;
    });

    const cancel = () => run('Événement annulé', async () => {
        const f = await askForm({
            title: 'Annuler l\'événement',
            intro: 'Les participants seront prévenus avec ce motif.',
            fields: [{ name: 'reason', label: 'Motif de l\'annulation', type: 'textarea', required: true, maxlength: 1000 }],
            submit: 'Annuler l\'événement',
            danger: true,
        });

        return f ? api.post(`${base}/annuler`, { reason: f.reason }) : null;
    });

    function draw() {
        const e = ev;
        const a = e.abilities;
        const cancelled = e.status.value === 'cancelled';

        ctx.setTitle('Événement', '#/evenements');

        const buttons = [];

        if (a.respond) {
            buttons.push(
                h('button', { class: 'btn primary', type: 'button', onclick: () => respond(true) }, 'Accepter'),
                h('button', { class: 'btn danger-o', type: 'button', onclick: () => respond(false) }, 'Décliner'),
            );
        }
        if (a.update) buttons.push(h('button', { class: 'btn', type: 'button', onclick: edit }, 'Modifier'));
        if (a.cancel) buttons.push(h('button', { class: 'btn danger-o', type: 'button', onclick: cancel }, 'Annuler l\'événement'));

        const person = p => h('div', { class: 'person-row' },
            h('span', {}, p.user.name, p.is_organizer ? h('span', { class: 'tag' }, 'Organisateur') : null),
            responseBadge(p.response),
            p.decline_reason ? h('div', { class: 'muted small reason pre' }, `Motif : ${p.decline_reason}`) : null);

        root.replaceChildren(
            h('section', { class: 'card event' },
                h('div', { class: 'row between' },
                    cancelled ? h('span', { class: 'badge st-cancelled' }, 'Annulé') : h('span', { class: 'tag event' }, 'Événement'),
                    !cancelled && e.my_response && !e.is_organizer ? responseBadge(e.my_response) : null),
                h('h2', {}, e.title),
                h('p', { class: 'muted' }, eventWhen(e)),
                e.location ? h('p', { class: 'small' }, `Lieu : ${e.location}`) : null,
                h('p', { class: 'muted small' }, e.is_organizer ? 'Vous organisez cet événement.' : `Organisé par ${e.organizer.name}`),
                e.visibility.value === 'confidential' ? h('span', { class: 'tag' }, 'Confidentiel') : null,
                e.priority.value !== 'normal' ? h('span', { class: `tag pr-${e.priority.value}` }, e.priority.label) : null),

            cancelled ? h('div', { class: 'alert danger' },
                h('strong', {}, 'Événement annulé'),
                h('div', { class: 'small pre' }, `${dt(e.cancelled_at)}${e.cancellation_reason ? ` — ${e.cancellation_reason}` : ''}`)) : null,

            buttons.length ? h('div', { class: 'actions' }, buttons) : null,

            e.description ? h('section', { class: 'card' }, h('p', { class: 'pre' }, e.description)) : null,

            h('section', { class: 'card' },
                h('strong', {}, `Participants (${e.participants.length})`),
                h('div', { class: 'muted small' }, `${e.counts.accepted} présent(s) · ${e.counts.pending} sans réponse · ${e.counts.declined} absent(s)`),
                h('div', {}, e.participants.map(person))),
        );
    }

    await load();

    return { refresh: () => load().catch(() => {}) };
}