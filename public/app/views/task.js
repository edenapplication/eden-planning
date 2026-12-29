import { api, ApiError } from 'api';
import {
    h, toast, askForm, confirmDialog, withPlanning, badge, dt, when, toInput, fromInput,
    RATINGS, PRIORITIES, fmtMinutes, slotMinutes,
} from 'ui';
import { countdown } from 'countdown';

export async function render(root, params, ctx) {
    const id = Number(params[0]);
    const base = `/api/taches/${id}`;
    const open = { history: false, comments: false };
    const loaded = { history: false, comments: false };
    let task = null;

    ctx.setTitle('Tâche', '#/taches');

    async function load() {
        const res = await api.get(base);

        task = res.data;
        loaded.history = false;
        ctx.cached(res.cached);
        draw();
    }

    // Appel de l'API avec contrôle de version (verrouillage optimiste)
    const call = (method, path, body = {}) => api[method](path ? `${base}/${path}` : base, { version: task.version, ...body });
    const post = (path, body) => call('post', path, body);

    async function run(successMessage, work) {
        try {
            const res = await work();

            if (!res) return; // annulé par l'utilisateur

            if (res.data && res.data.id === id) task = res.data;

            loaded.history = false;
            draw();

            if (successMessage) toast(successMessage, 'success');
        } catch (e) {
            if (e instanceof ApiError && e.code === 'stale_version') {
                toast('La tâche a changé entre-temps : mise à jour.', 'error');
                await load();

                return;
            }

            toast(e.message || 'Une erreur est survenue.', 'error');
        }
    }

    const reasonForm = (title, label, { danger = false, submit = 'Valider' } = {}) =>
        askForm({ title, danger, submit, fields: [{ name: 'reason', label, type: 'textarea', required: true, maxlength: 1000 }] });

    const userOptions = async exclude => (await api.get('/api/utilisateurs', { usage: 'assign' })).data
        .filter(u => !exclude.includes(u.id))
        .map(u => ({ value: u.id, label: u.name + (u.job_title ? ` — ${u.job_title}` : '') }));

    // ------------------------------------------------------------ Actions

    const A = {
        accept: () => run('Tâche acceptée', async () => {
            const f = await askForm({
                title: 'Accepter la tâche',
                fields: [{ name: 'minutes', label: 'Votre estimation de durée (minutes, facultatif)', type: 'number', min: 1 }],
                submit: 'Accepter',
            });

            return f ? post('accepter', { estimated_minutes: f.minutes }) : null;
        }),

        reject: () => run('Tâche refusée', async () => {
            const f = await reasonForm('Refuser la tâche', 'Motif du refus', { danger: true, submit: 'Refuser' });

            return f ? post('refuser', { reason: f.reason }) : null;
        }),

        start: () => run('Tâche démarrée', () => post('demarrer')),
        resume: () => run('Tâche reprise', () => post('reprendre')),
        liftSuspension: () => run('Suspension levée', () => post('lever-suspension')),

        pause: () => run('Tâche mise en pause', async () => {
            const f = await reasonForm('Mettre en pause', 'Motif de la pause', { submit: 'Mettre en pause' });

            return f ? post('pause', { reason: f.reason }) : null;
        }),

        suspend: () => run('Tâche suspendue', async () => {
            const f = await reasonForm('Suspendre la tâche', 'Motif de la suspension', { submit: 'Suspendre' });

            return f ? post('suspendre', { reason: f.reason }) : null;
        }),

        complete: () => run('Tâche terminée', async () => {
            const ok = await confirmDialog({ title: 'Terminer la tâche', message: 'Confirmez-vous que cette tâche est terminée ?', confirm: 'Terminer' });

            return ok ? post('terminer') : null;
        }),

        cancel: () => run('Tâche annulée', async () => {
            const f = await reasonForm('Annuler la tâche', 'Motif de l\'annulation', { danger: true, submit: 'Annuler la tâche' });

            return f ? post('annuler', { reason: f.reason }) : null;
        }),

        reassign: () => run('Tâche réattribuée', async () => {
            const fixed = task.planning_mode === 'fixed_slot';
            const options = await userOptions([task.requester.id]);
            const fields = [{ name: 'assignee_id', label: 'Nouvel exécutant', type: 'select', required: true, options }];
            const pastStart = !task.planned_start_at || new Date(task.planned_start_at) <= new Date();
            const pastDue = !task.due_at || new Date(task.due_at) <= new Date();

            if (fixed) {
                fields.push(
                    { name: 'start', label: pastStart ? 'Nouveau début' : 'Nouveau début (facultatif)', type: 'datetime', required: pastStart, value: pastStart ? '' : toInput(task.planned_start_at) },
                    { name: 'duration', label: 'Durée (minutes)', type: 'number', min: 5, value: slotMinutes(task) || 60 },
                );
            } else {
                fields.push({ name: 'due', label: pastDue ? 'Nouvelle échéance' : 'Nouvelle échéance (facultatif)', type: 'datetime', required: pastDue, value: pastDue ? '' : toInput(task.due_at) });
            }

            const f = await askForm({ title: 'Réattribuer la tâche', fields, submit: 'Réattribuer' });

            if (!f) return null;

            const slot = {};

            if (fixed && f.start) {
                slot.planned_start_at = fromInput(f.start);
                slot.duration_minutes = f.duration;
            } else if (!fixed && f.due) {
                slot.due_at = fromInput(f.due);
            }

            return withPlanning(opts => post('reattribuer', { assignee_id: Number(f.assignee_id), ...slot, ...opts }));
        }),

        update: () => run('Tâche modifiée', async () => {
            const fixed = task.planning_mode === 'fixed_slot';
            const awaiting = ['pending_acceptance', 'scheduled'].includes(task.status.value);
            const closedLike = ['rejected', 'expired'].includes(task.status.value);
            const slotEditable = fixed && awaiting;
            const dueEditable = !closedLike && !(fixed && awaiting);

            const fields = [
                { name: 'title', label: 'Titre', required: true, maxlength: 200, value: task.title },
                { name: 'description', label: 'Description', type: 'textarea', value: task.description || '' },
                { name: 'priority', label: 'Priorité', type: 'select', required: true, options: PRIORITIES.map(([value, label]) => ({ value, label })), value: task.priority.value },
                { name: 'location', label: 'Lieu', value: task.location || '' },
            ];

            if (slotEditable) {
                fields.push(
                    { name: 'start', label: 'Début', type: 'datetime', required: true, value: toInput(task.planned_start_at) },
                    { name: 'duration', label: 'Durée (minutes)', type: 'number', min: 5, required: true, value: slotMinutes(task) },
                );
            } else if (dueEditable) {
                fields.push({ name: 'due', label: 'Échéance', type: 'datetime', value: toInput(task.due_at) });
            }

            const f = await askForm({
                title: 'Modifier la tâche',
                intro: slotEditable ? 'Changer le créneau demandera une nouvelle acceptation à l\'exécutant.' : null,
                fields,
                submit: 'Enregistrer',
            });

            if (!f) return null;

            // Seuls les champs réellement modifiés sont envoyés
            const body = {};

            if (f.title !== task.title) body.title = f.title;
            if ((f.description || null) !== (task.description || null)) body.description = f.description;
            if (f.priority !== task.priority.value) body.priority = f.priority;
            if ((f.location || null) !== (task.location || null)) body.location = f.location;

            if (slotEditable) {
                if (fromInput(f.start) !== fromInput(toInput(task.planned_start_at))) body.planned_start_at = fromInput(f.start);
                if (f.duration !== slotMinutes(task)) body.duration_minutes = f.duration;
            } else if (dueEditable && f.due && fromInput(f.due) !== fromInput(toInput(task.due_at))) {
                body.due_at = fromInput(f.due);
            }

            if (!Object.keys(body).length) {
                toast('Aucune modification.');

                return null;
            }

            return withPlanning(opts => call('patch', '', { ...body, ...opts }));
        }),

        requestTransfer: () => run('Demande de transfert envoyée', async () => {
            const options = await userOptions([task.requester.id, task.assignee.id]);
            const f = await askForm({
                title: 'Demander un transfert',
                intro: 'Le demandeur décidera de cette demande.',
                fields: [
                    { name: 'to', label: 'Transférer à', type: 'select', required: true, options },
                    { name: 'reason', label: 'Motif', type: 'textarea', required: true, maxlength: 1000 },
                ],
                submit: 'Envoyer',
            });

            return f ? post('transferts', { to_user_id: Number(f.to), reason: f.reason }) : null;
        }),

        requestExtension: () => run('Demande de prolongation envoyée', async () => {
            const f = await askForm({
                title: 'Demander une prolongation',
                intro: `Échéance actuelle : ${dt(task.due_at)}`,
                fields: [
                    { name: 'due', label: 'Nouvelle échéance', type: 'datetime', required: true },
                    { name: 'reason', label: 'Motif', type: 'textarea', required: true, maxlength: 1000 },
                ],
                submit: 'Envoyer',
            });

            return f ? post('prolongations', { proposed_due_at: fromInput(f.due), reason: f.reason }) : null;
        }),

        evaluate: (edit = false) => run(edit ? 'Évaluation modifiée' : 'Évaluation enregistrée', async () => {
            const current = edit ? task.evaluation : null;
            const f = await askForm({
                title: edit ? 'Modifier l\'évaluation' : 'Évaluer la tâche',
                fields: [
                    { name: 'rating', label: 'Appréciation', type: 'select', required: true, options: RATINGS.map(([value, label]) => ({ value, label })), value: current ? current.rating.value : '' },
                    { name: 'comment', label: 'Commentaire (facultatif)', type: 'textarea', maxlength: 2000, value: current ? current.comment || '' : '' },
                ],
                submit: 'Enregistrer',
            });

            if (!f) return null;

            return edit
                ? api.put(`${base}/evaluation`, { rating: f.rating, comment: f.comment })
                : api.post(`${base}/evaluation`, { rating: f.rating, comment: f.comment });
        }),

        rework: () => run('Tâche renvoyée pour correction', async () => {
            const f = await askForm({
                title: 'À refaire',
                fields: [
                    { name: 'reason', label: 'Ce qui doit être refait', type: 'textarea', required: true, maxlength: 1000 },
                    { name: 'due', label: 'Nouvelle échéance (facultatif)', type: 'datetime' },
                ],
                submit: 'Renvoyer',
            });

            return f ? post('refaire', { reason: f.reason, new_due_at: fromInput(f.due) }) : null;
        }),

        decideTransfer: approve => run(approve ? 'Transfert accepté' : 'Transfert refusé', async () => {
            const request = task.pending_transfer;

            if (!approve) {
                const f = await reasonForm('Refuser le transfert', 'Motif du refus', { danger: true, submit: 'Refuser' });

                return f ? api.post(`/api/transferts/${request.id}/decision`, { approve: false, reason: f.reason, version: task.version }) : null;
            }

            const send = (slot = {}) => withPlanning(opts =>
                api.post(`/api/transferts/${request.id}/decision`, { approve: true, version: task.version, ...slot, ...opts }));

            try {
                return await send();
            } catch (e) {
                // Tâche déjà commencée : un nouveau créneau ou une nouvelle échéance est nécessaire
                if (!(e instanceof ApiError) || !['slot_in_past', 'due_in_past'].includes(e.code)) throw e;

                const fixed = task.planning_mode === 'fixed_slot';
                const f = await askForm({
                    title: 'Nouveau planning',
                    intro: 'Indiquez quand la nouvelle personne doit s\'en charger.',
                    fields: fixed
                        ? [
                            { name: 'start', label: 'Nouveau début', type: 'datetime', required: true },
                            { name: 'duration', label: 'Durée (minutes)', type: 'number', min: 5, required: true, value: slotMinutes(task) || 60 },
                        ]
                        : [{ name: 'due', label: 'Nouvelle échéance', type: 'datetime', required: true }],
                    submit: 'Valider le transfert',
                });

                if (!f) return null;

                return send(fixed
                    ? { planned_start_at: fromInput(f.start), duration_minutes: f.duration }
                    : { due_at: fromInput(f.due) });
            }
        }),

        cancelTransfer: () => run('Demande retirée', () => api.del(`/api/transferts/${task.pending_transfer.id}`)),

        decideExtension: approve => run(approve ? 'Prolongation accordée' : 'Prolongation refusée', async () => {
            const request = task.pending_extension;

            if (approve) return api.post(`/api/prolongations/${request.id}/decision`, { approve: true, version: task.version });

            const f = await reasonForm('Refuser la prolongation', 'Motif du refus', { danger: true, submit: 'Refuser' });

            return f ? api.post(`/api/prolongations/${request.id}/decision`, { approve: false, reason: f.reason, version: task.version }) : null;
        }),

        cancelExtension: () => run('Demande retirée', () => api.del(`/api/prolongations/${task.pending_extension.id}`)),

        manageShare: () => run('Partage mis à jour', async () => {
            const users = (await api.get('/api/utilisateurs', { usage: 'share' })).data
                .filter(u => u.id !== task.requester.id && u.id !== task.assignee.id);
            const current = (task.shared_with || []).map(p => p.id);

            const f = await askForm({
                title: 'Personnes autorisées à voir cette tâche',
                intro: 'Le demandeur et l\'exécutant la voient toujours.',
                fields: [{ name: 'ids', type: 'checkboxes', options: users.map(u => ({ value: u.id, label: u.name })), value: current }],
                submit: 'Enregistrer',
            });

            if (!f) return null;

            const wanted = f.ids.map(Number);
            const add = wanted.filter(x => !current.includes(x));
            const remove = current.filter(x => !wanted.includes(x));

            if (add.length) await api.put(`${base}/partage`, { user_ids: add });
            for (const userId of remove) await api.del(`${base}/partage/${userId}`);

            return api.get(base);
        }),
    };

    // ------------------------------------------------------------ Rendu

    function draw() {
        const t = task;
        const can = key => !!t.abilities[key];

        ctx.setTitle('Tâche', '#/taches');

        const rows = [
            ['Demandeur', t.requester && t.requester.name],
            ['Exécutant', t.assignee && (t.assignee.name + (t.is_personal ? ' (tâche personnelle)' : ''))],
            ['Catégorie', t.category],
            ['Lieu', t.location],
            ['Référence', t.client_reference],
            ['Durée estimée (demandeur)', t.estimated_minutes_requester ? fmtMinutes(t.estimated_minutes_requester) : null],
            ['Durée estimée (exécutant)', t.estimated_minutes_assignee ? fmtMinutes(t.estimated_minutes_assignee) : null],
            ['Échéance initiale', t.original_due_at && t.original_due_at !== t.due_at ? dt(t.original_due_at) : null],
            ['Acceptée le', dt(t.accepted_at)],
            ['Démarrée le', dt(t.actual_start_at)],
            ['Terminée le', dt(t.actual_end_at)],
            ['Annulée le', dt(t.cancelled_at)],
            ['Motif d\'annulation', t.cancellation_reason],
            ['Origine', { manual: 'Saisie', voice: 'Dictée vocale', recurrence: 'Récurrence' }[t.source]],
        ].filter(([, v]) => v);

        const buttons = [
            ['accept', 'Accepter', 'primary', A.accept],
            ['reject', 'Refuser', 'danger-o', A.reject],
            ['start', 'Démarrer', 'primary', A.start],
            ['resume', 'Reprendre', 'primary', A.resume],
            ['pause', 'Mettre en pause', '', A.pause],
            ['complete', 'Terminer', 'primary', A.complete],
            ['evaluate', 'Évaluer', 'primary', () => A.evaluate(false)],
            ['edit_evaluation', 'Modifier l\'évaluation', '', () => A.evaluate(true)],
            ['rework', 'À refaire', '', A.rework],
            ['lift_suspension', 'Lever la suspension', 'primary', A.liftSuspension],
            ['suspend', 'Suspendre', '', A.suspend],
            ['request_extension', 'Demander une prolongation', '', A.requestExtension],
            ['request_transfer', 'Demander un transfert', '', A.requestTransfer],
            ['update', 'Modifier', '', A.update],
            ['reassign', 'Réattribuer', '', A.reassign],
            ['cancel', 'Annuler la tâche', 'danger-o', A.cancel],
        ].filter(([key]) => can(key));

        const pendingBox = (title, text, decide, cancelKey, onApprove, onReject, onCancel) => h('div', { class: 'alert info' },
            h('strong', {}, title),
            h('div', { class: 'small' }, text),
            h('div', { class: 'actions' },
                can(decide) ? h('button', { class: 'btn primary small', onclick: onApprove }, 'Accepter') : null,
                can(decide) ? h('button', { class: 'btn danger-o small', onclick: onReject }, 'Refuser') : null,
                can(cancelKey) ? h('button', { class: 'btn small', onclick: onCancel }, 'Retirer ma demande') : null));

        root.replaceChildren(
            h('section', { class: 'card' },
                h('div', { class: 'row between' }, badge(t.status),
                    t.priority.value !== 'normal' ? h('span', { class: `tag pr-${t.priority.value}` }, t.priority.label) : null),
                h('h2', {}, t.title),
                h('p', { class: 'muted' }, when(t)),
                countdown(t, { big: true }),
                t.is_priority ? h('span', { class: 'tag priority' }, 'Priorité') : null,
                t.visibility.value === 'confidential' ? h('span', { class: 'tag' }, 'Confidentielle') : null),

            t.open_pause ? h('div', { class: 'alert' },
                h('strong', {}, t.open_pause.type === 'suspension' ? 'Tâche suspendue' : 'Tâche en pause'),
                h('div', { class: 'small' }, `Depuis ${dt(t.open_pause.started_at)} — ${t.open_pause.reason}`)) : null,

            t.pending_transfer ? pendingBox(
                'Demande de transfert',
                `${t.pending_transfer.from.name} → ${t.pending_transfer.to.name} · ${t.pending_transfer.reason}`,
                'decide_transfer', 'cancel_transfer',
                () => A.decideTransfer(true), () => A.decideTransfer(false), A.cancelTransfer) : null,

            t.pending_extension ? pendingBox(
                'Demande de prolongation',
                `${dt(t.pending_extension.previous_due_at)} → ${dt(t.pending_extension.proposed_due_at)} · ${t.pending_extension.reason}`,
                'decide_extension', 'cancel_extension',
                () => A.decideExtension(true), () => A.decideExtension(false), A.cancelExtension) : null,

            buttons.length ? h('div', { class: 'actions' }, buttons.map(([, label, style, handler]) =>
                h('button', { class: `btn ${style}`, type: 'button', onclick: e => { e.currentTarget.disabled = true; Promise.resolve(handler()).finally(() => { e.currentTarget.disabled = false; }); } }, label))) : null,

            t.description ? h('section', { class: 'card' }, h('p', { class: 'pre' }, t.description)) : null,

            h('section', { class: 'card' }, h('dl', { class: 'kv' }, rows.map(([k, v]) => [h('dt', {}, k), h('dd', {}, v)]))),

            t.evaluation ? h('section', { class: 'card' },
                h('strong', {}, `Évaluation : ${t.evaluation.rating.label}`),
                t.evaluation.comment ? h('p', { class: 'pre' }, t.evaluation.comment) : null,
                h('div', { class: 'muted small' }, `Le ${dt(t.evaluation.evaluated_at)}${t.evaluation.edited_at ? ` (modifiée le ${dt(t.evaluation.edited_at)})` : ''}`)) : null,

            t.shared_with !== null && t.visibility.value === 'confidential' ? h('section', { class: 'card' },
                h('strong', {}, 'Partagée avec'),
                h('p', { class: 'small' }, t.shared_with.length ? t.shared_with.map(p => p.name).join(', ') : 'Personne d\'autre.'),
                can('share') ? h('button', { class: 'btn small', onclick: A.manageShare }, 'Gérer le partage') : null) : null,

            historySection(),
            commentsSection(),
        );
    }

    function historySection() {
        const body = h('div', {}, h('div', { class: 'loading' }, 'Chargement…'));
        const details = h('details', { class: 'card', open: open.history }, h('summary', {}, 'Historique'), body);

        async function fill() {
            try {
                const entries = (await api.get(`${base}/historique`)).data;

                loaded.history = true;
                body.replaceChildren(h('ul', { class: 'timeline' }, entries.map(e => h('li', {},
                    h('strong', {}, e.label),
                    h('div', { class: 'muted small' }, `${dt(e.created_at)} · ${e.actor ? e.actor.name : 'Système'}`),
                    e.reason ? h('div', { class: 'small pre' }, e.reason) : null))));
            } catch (e) {
                body.replaceChildren(h('p', { class: 'muted' }, e.message));
            }
        }

        details.addEventListener('toggle', () => {
            open.history = details.open;
            if (details.open && !loaded.history) fill();
        });

        if (open.history) fill();

        return details;
    }

    function commentsSection() {
        const list = h('div', {}, h('div', { class: 'loading' }, 'Chargement…'));
        const details = h('details', { class: 'card', open: open.comments }, h('summary', {}, 'Commentaires'), list);

        const line = c => h('div', { class: 'comment' },
            h('strong', {}, c.user.name), ' ', h('span', { class: 'muted small' }, dt(c.created_at)),
            h('div', { class: 'pre' }, c.body));

        async function fill() {
            try {
                const comments = (await api.get(`${base}/commentaires`)).data;

                loaded.comments = true;
                list.replaceChildren(...(comments.length ? comments.map(line) : [h('p', { class: 'muted small' }, 'Aucun commentaire.')]));

                if (task.abilities.comment) {
                    const input = h('textarea', { rows: 2, placeholder: 'Écrire un commentaire…', maxlength: 2000 });
                    const send = h('button', { class: 'btn primary small', type: 'button' }, 'Envoyer');

                    send.addEventListener('click', async () => {
                        const body = input.value.trim();

                        if (!body) return;

                        send.disabled = true;

                        try {
                            const res = await api.post(`${base}/commentaires`, { body });

                            list.querySelector('p.muted')?.remove();
                            list.insertBefore(line(res.data), list.querySelector('.compose'));
                            input.value = '';
                        } catch (e) {
                            toast(e.message, 'error');
                        } finally {
                            send.disabled = false;
                        }
                    });

                    list.append(h('div', { class: 'compose form' }, input, h('div', { class: 'actions' }, send)));
                }
            } catch (e) {
                list.replaceChildren(h('p', { class: 'muted' }, e.message));
            }
        }

        details.addEventListener('toggle', () => {
            open.comments = details.open;
            if (details.open && !loaded.comments) fill();
        });

        if (open.comments) fill();

        return details;
    }

    await load();

    return { refresh: () => load().catch(() => {}) };
}