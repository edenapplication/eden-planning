import { api, ApiError } from 'api';
import { h, toast, askForm, confirmDialog, empty, toInput, fromInput, PRIORITIES, TZ } from 'ui';

const F_D = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, weekday: 'short', day: 'numeric', month: 'short' });
const F_T = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
const F_DT = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

export function eventWhen(e) {
    const s = new Date(e.starts_at);
    const f = new Date(e.ends_at);

    return F_D.format(s) === F_D.format(f)
        ? `${F_D.format(s)}, ${F_T.format(s)} – ${F_T.format(f)}`
        : `${F_DT.format(s)} → ${F_DT.format(f)}`;
}

export const responseBadge = r => h('span', { class: `badge resp-${r.value}` }, r.label);

export function eventCard(e) {
    const cancelled = e.status.value === 'cancelled';

    return h('a', { class: 'card event', href: `#/evenement/${e.id}` },
        h('div', { class: 'row between' },
            h('span', { class: 'title' }, e.title),
            cancelled ? h('span', { class: 'badge st-cancelled' }, 'Annulé') : (e.my_response && !e.is_organizer ? responseBadge(e.my_response) : null)),
        h('div', { class: 'muted small' }, eventWhen(e)),
        h('div', { class: 'muted small' }, [
            e.location,
            e.is_organizer ? 'Vous organisez' : `Organisé par ${e.organizer.name}`,
            `${e.participants_count} participant(s)`,
        ].filter(Boolean).join(' · ')),
        e.visibility.value === 'confidential' ? h('span', { class: 'tag' }, 'Confidentiel') : null);
}

function conflictsText(conflicts) {
    return conflicts.map(c => {
        const parts = [];

        if (c.tasks.length) parts.push(`${c.tasks.length} tâche(s)`);
        if (c.events.length) parts.push(`${c.events.length} autre(s) événement(s)`);
        c.absences.forEach(a => parts.push(a.label.toLowerCase()));

        return `• ${c.user.name} : ${parts.join(', ')}`;
    }).join('\n');
}

/**
 * Formulaire de création (event = null) ou de modification.
 * Retourne le détail de l'événement enregistré, ou null si l'utilisateur renonce.
 */
export async function openEventForm(event = null) {
    const users = (await api.get('/api/utilisateurs', { usage: 'share' })).data;
    const started = !!event && new Date(event.starts_at) <= new Date();
    const hour = Math.ceil(Date.now() / 3600000) * 3600000;

    const fields = [
        { name: 'title', label: 'Titre', required: true, maxlength: 200, value: event ? event.title : '' },
        { name: 'description', label: 'Description', type: 'textarea', value: event ? event.description || '' : '' },
        { name: 'location', label: 'Lieu', maxlength: 255, value: event ? event.location || '' : '' },
    ];

    if (!started) {
        fields.push(
            { name: 'start', label: 'Début', type: 'datetime', required: true, value: event ? toInput(event.starts_at) : toInput(new Date(hour).toISOString()) },
            { name: 'end', label: 'Fin', type: 'datetime', required: true, value: event ? toInput(event.ends_at) : toInput(new Date(hour + 3600000).toISOString()) },
        );
    }

    fields.push(
        { name: 'priority', label: 'Priorité', type: 'select', required: true, options: PRIORITIES.map(([value, label]) => ({ value, label })), value: event ? event.priority.value : 'normal' },
        { name: 'visibility', label: 'Visibilité', type: 'select', required: true, value: event ? event.visibility.value : 'normal',
            options: [{ value: 'normal', label: 'Normale' }, { value: 'confidential', label: 'Confidentielle (participants seulement)' }] },
        { name: 'participants', label: 'Participants', type: 'checkboxes', options: users.map(u => ({ value: u.id, label: u.name })),
            value: event ? event.participants.filter(p => !p.is_organizer).map(p => p.user.id) : [] },
    );

    const f = await askForm({
        title: event ? 'Modifier l\'événement' : 'Nouvel événement',
        intro: event && !started ? 'Changer l\'horaire demandera une nouvelle confirmation aux participants.' : null,
        fields,
        submit: event ? 'Enregistrer' : 'Créer',
    });

    if (!f) return null;

    const body = {
        title: f.title,
        description: f.description,
        location: f.location,
        priority: f.priority,
        visibility: f.visibility,
        participant_ids: f.participants.map(Number),
    };

    if (!started) {
        body.starts_at = fromInput(f.start);
        body.ends_at = fromInput(f.end);
    }

    const send = extra => (event
        ? api.patch(`/api/evenements/${event.id}`, { ...body, ...extra })
        : api.post('/api/evenements', { ...body, ...extra }));

    try {
        return (await send({})).data;
    } catch (e) {
        if (!(e instanceof ApiError) || e.code !== 'event_conflicts') throw e;

        const ok = await confirmDialog({
            title: 'Conflits de planning',
            message: `${conflictsText(e.context.conflicts)}\n\nLes tâches ne seront pas déplacées : leurs demandeurs seront prévenus.`,
            confirm: event ? 'Enregistrer malgré tout' : 'Créer malgré tout',
            danger: true,
        });

        if (!ok) return null;

        return (await send({ acknowledge_conflicts: true })).data;
    }
}

// L'onglet choisi est conservé en revenant depuis le détail
const state = { scope: 'upcoming' };
const SCOPES = [['upcoming', 'À venir'], ['invitations', 'Invitations'], ['past', 'Passés']];

export async function render(root, params, ctx) {
    ctx.setTitle('Événements', '#/agenda');

    const canCreate = ctx.user.permissions.includes('events.create');
    const chips = h('div', { class: 'chips' });
    const list = h('div', {});
    const more = h('button', { type: 'button', class: 'btn big', hidden: true }, 'Voir plus');
    const create = canCreate ? h('button', { class: 'btn primary big', type: 'button' }, 'Nouvel événement') : null;
    let page = 1;

    const drawChips = () => chips.replaceChildren(...SCOPES.map(([value, label]) => h('button', {
        type: 'button',
        class: `chip${state.scope === value ? ' on' : ''}`,
        onclick: () => { state.scope = value; drawChips(); load(true); },
    }, label)));

    async function load(reset) {
        if (reset) {
            page = 1;
            list.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));
        }

        try {
            const res = await api.get('/api/evenements', { scope: state.scope, page, per_page: 20 });

            ctx.cached(res.cached);

            if (reset) list.replaceChildren();
            if (reset && !res.data.length) list.append(empty(state.scope === 'invitations' ? 'Aucune invitation en attente.' : 'Aucun événement.'));

            res.data.forEach(e => list.append(eventCard(e)));
            more.hidden = res.meta.current_page >= res.meta.last_page;
        } catch (e) {
            if (reset) list.replaceChildren();
            toast(e.message, 'error');
        }
    }

    if (create) {
        create.addEventListener('click', async () => {
            create.disabled = true;

            try {
                const created = await openEventForm(null);

                if (created) {
                    toast('Événement créé.', 'success');
                    location.hash = `#/evenement/${created.id}`;
                }
            } catch (e) {
                toast(e.message || 'Création impossible.', 'error');
            } finally {
                create.disabled = false;
            }
        });
    }

    more.addEventListener('click', () => { page += 1; load(false); });

    drawChips();
    root.replaceChildren(...[create, chips, list, more].filter(Boolean));
    await load(true);

    return { refresh: () => load(true) };
}