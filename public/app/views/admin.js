import { api } from 'api';
import { h, toast, sheet, confirmDialog, dt, empty, TZ } from 'ui';

const WEEKDAYS = [[1, 'Lundi'], [2, 'Mardi'], [3, 'Mercredi'], [4, 'Jeudi'], [5, 'Vendredi'], [6, 'Samedi'], [7, 'Dimanche']];
const SHORT = { 1: 'Lun', 2: 'Mar', 3: 'Mer', 4: 'Jeu', 5: 'Ven', 6: 'Sam', 7: 'Dim' };

const keyDate = key => new Date(`${key}T00:00:00Z`);
const fmtLong = key => new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(keyDate(key));
const fmtShort = key => new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', weekday: 'short', day: 'numeric', month: 'long' }).format(keyDate(key));
const addDay = key => { const d = keyDate(key); d.setUTCDate(d.getUTCDate() + 1); return d.toISOString().slice(0, 10); };
const todayKey = () => new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const minusMinute = iso => new Date(new Date(iso).getTime() - 60000).toISOString();

// ------------------------------------------------------------------ Formulaires

function buildField(f) {
    const id = `a_${f.name}_${Math.random().toString(36).slice(2, 7)}`;
    const label = f.label ? h('label', { for: id }, f.label + (f.required ? ' *' : '')) : null;
    const help = f.help ? h('div', { class: 'muted small' }, f.help) : null;
    const wrap = (input, get) => ({ get, el: h('div', { class: 'field' }, label, input, help) });

    switch (f.type) {
        case 'custom':
            return { el: f.node, get: f.get };

        case 'checkbox': {
            const input = h('input', { id, type: 'checkbox', checked: !!f.value });

            return { get: () => input.checked, el: h('div', { class: 'field' }, h('label', { class: 'check' }, input, f.label), help) };
        }

        case 'select': {
            const input = h('select', { id, required: f.required },
                h('option', { value: '' }, f.placeholder || 'Choisir…'),
                (f.options || []).map(o => h('option', { value: String(o.value) }, o.label)));

            input.value = f.value === null || f.value === undefined ? '' : String(f.value);

            return wrap(input, () => input.value || null);
        }

        case 'checkboxes': {
            const selected = (f.value || []).map(String);
            const boxes = (f.options || []).map(o => h('label', { class: 'check' },
                h('input', { type: 'checkbox', value: String(o.value), checked: selected.includes(String(o.value)) }), o.label));

            return {
                get: () => boxes.map(b => b.querySelector('input')).filter(i => i.checked).map(i => i.value),
                el: h('div', { class: 'field' }, label, h('div', { class: 'checks' }, boxes), help),
            };
        }

        case 'textarea': {
            const input = h('textarea', { id, rows: f.rows || 3, maxlength: f.maxlength, required: f.required });

            input.value = f.value ?? '';

            return wrap(input, () => input.value.trim() || null);
        }

        case 'number': {
            const input = h('input', { id, type: 'number', min: f.min, max: f.max, step: f.step || 1, required: f.required, inputmode: 'numeric' });

            input.value = f.value ?? '';

            return wrap(input, () => (input.value === '' ? null : Number(input.value)));
        }

        default: {
            const input = h('input', { id, type: f.type || 'text', maxlength: f.maxlength, required: f.required, placeholder: f.placeholder, autocomplete: 'off' });

            input.value = f.value ?? '';

            return wrap(input, () => input.value.trim() || null);
        }
    }
}

/** Formulaire en fenêtre du bas. Retourne {champ: valeur} ou null si annulé. */
function adminForm({ title, intro, fields, submit = 'Enregistrer', danger = false }) {
    return new Promise(resolve => {
        const built = fields.map(buildField);
        let close;

        const form = h('form', { class: 'form' },
            intro ? h('p', { class: 'muted small pre' }, intro) : null,
            built.map(b => b.el),
            h('div', { class: 'actions' },
                h('button', { type: 'button', class: 'btn', onclick: () => { close(); resolve(null); } }, 'Annuler'),
                h('button', { type: 'submit', class: `btn ${danger ? 'danger' : 'primary'}` }, submit)));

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

/** Affiche un mot de passe provisoire une seule fois. */
function showSecret({ title, intro, password }) {
    return new Promise(resolve => {
        let close;
        const input = h('input', { type: 'text', readonly: true, value: password, style: 'width:100%;padding:12px;font:600 1.2rem monospace;text-align:center;' });
        const copy = h('button', { type: 'button', class: 'btn small' }, 'Copier');

        copy.addEventListener('click', async () => {
            input.select();

            try {
                await navigator.clipboard.writeText(password);
                toast('Copié.', 'success');
            } catch {
                toast('Sélectionné : copiez-le manuellement.');
            }
        });

        close = sheet(title, h('div', { class: 'form' },
            h('p', { class: 'muted small pre' }, intro),
            input,
            h('div', { class: 'actions' }, copy, h('button', { type: 'button', class: 'btn primary', onclick: () => { close(); resolve(); } }, 'J\'ai noté le mot de passe'))), () => resolve());
    });
}

const fail = e => toast(e.message || 'Une erreur est survenue.', 'error');

// ------------------------------------------------------------------ Page

export async function render(root, params, ctx) {
    const can = p => ctx.user.permissions.includes(p);
    const section = params[0] || null;

    const sections = [
        { id: 'utilisateurs', label: 'Utilisateurs', help: 'Comptes, niveaux hiérarchiques, rôles, services', perm: 'users.manage', run: usersSection },
        { id: 'horaires', label: 'Horaires de travail', help: 'Jours travaillés, heures et pauses', perm: 'schedules.manage', run: schedulesSection },
        { id: 'absences', label: 'Congés et absences', help: 'Les demandeurs des tâches concernées sont prévenus', perm: 'schedules.manage', run: absencesSection },
        { id: 'feries', label: 'Jours fériés', help: 'Fixes chaque année ou ponctuels', perm: 'holidays.manage', run: holidaysSection },
        { id: 'categories', label: 'Catégories de tâches', help: 'Terrain, administratif, rendez-vous…', perm: 'settings.manage', run: categoriesSection },
        { id: 'parametres', label: 'Paramètres', help: 'Rappels, planning, sécurité, voix', perm: 'settings.manage', run: settingsSection },
    ].filter(s => can(s.perm));

    if (!section) {
        ctx.setTitle('Administration', '#/');
        root.replaceChildren(...(sections.length
            ? sections.map(s => h('a', { class: 'card', href: `#/admin/${s.id}` }, h('strong', {}, s.label), h('div', { class: 'muted small' }, s.help)))
            : [empty('Aucune section d\'administration disponible pour votre compte.')]));

        return null;
    }

    const found = sections.find(s => s.id === section);

    if (!found) {
        ctx.setTitle('Administration', '#/');
        root.replaceChildren(h('div', { class: 'card' }, 'Section introuvable ou non autorisée.'));

        return null;
    }

    ctx.setTitle(found.label, '#/admin');

    return found.run(root, ctx);
}

// ------------------------------------------------------------------ Utilisateurs

async function usersSection(root, ctx) {
    const me = ctx.user;
    let refs = (await api.get('/api/admin/references')).data;
    const state = { q: '', status: 'active' };
    const list = h('div', {});
    const chips = h('div', { class: 'chips' });
    const search = h('input', { class: 'search', type: 'search', placeholder: 'Rechercher (nom, identifiant)…' });
    const addUser = h('button', { class: 'btn primary small', type: 'button' }, 'Nouvel utilisateur');
    const addService = h('button', { class: 'btn small', type: 'button' }, 'Nouveau service');
    let timer;

    const userFields = u => [
        { name: 'first_name', label: 'Prénom', required: true, maxlength: 100, value: u.first_name },
        { name: 'last_name', label: 'Nom', required: true, maxlength: 100, value: u.last_name },
        { name: 'login', label: 'Identifiant de connexion', required: true, maxlength: 50, value: u.login, help: 'Minuscules, chiffres, point, tiret ou souligné.' },
        { name: 'job_title', label: 'Fonction', maxlength: 150, value: u.job_title },
        { name: 'service_id', label: 'Service', type: 'select', placeholder: 'Aucun', options: refs.services.map(s => ({ value: s.id, label: s.name })), value: u.service ? u.service.id : null },
        { name: 'hierarchy_level', label: 'Niveau hiérarchique', type: 'number', min: 0, max: 20, required: true, value: u.hierarchy_level, help: '0 = direction générale. Plus le nombre est grand, plus le niveau est bas.' },
        { name: 'manager_id', label: 'Responsable direct', type: 'select', placeholder: 'Aucun', options: refs.users.filter(x => x.id !== u.id).map(x => ({ value: x.id, label: x.name })), value: u.manager ? u.manager.id : null },
        { name: 'work_schedule_id', label: 'Horaire de travail', type: 'select', placeholder: 'Aucun', options: refs.schedules.map(s => ({ value: s.id, label: s.name })), value: u.work_schedule ? u.work_schedule.id : null },
        { name: 'email', label: 'E-mail', type: 'email', maxlength: 255, value: u.email },
        { name: 'phone', label: 'Téléphone', type: 'tel', maxlength: 30, value: u.phone },
        { name: 'color', label: 'Couleur dans l\'agenda', type: 'color', value: u.color || '#64748B' },
        { name: 'role_ids', label: 'Rôles', type: 'checkboxes', options: refs.roles.map(r => ({ value: r.id, label: r.label })), value: u.role_ids || [] },
    ];

    const toBody = f => ({
        first_name: f.first_name,
        last_name: f.last_name,
        login: (f.login || '').toLowerCase(),
        job_title: f.job_title,
        service_id: f.service_id ? Number(f.service_id) : null,
        hierarchy_level: Number(f.hierarchy_level),
        manager_id: f.manager_id ? Number(f.manager_id) : null,
        work_schedule_id: f.work_schedule_id ? Number(f.work_schedule_id) : null,
        email: f.email,
        phone: f.phone,
        color: f.color,
        role_ids: (f.role_ids || []).map(Number),
    });

    async function refreshRefs() {
        refs = (await api.get('/api/admin/references')).data;
    }

    async function create() {
        const f = await adminForm({
            title: 'Nouvel utilisateur',
            intro: 'Un mot de passe provisoire sera généré. La personne devra le changer à sa première connexion.',
            fields: userFields({ hierarchy_level: 5, role_ids: [] }),
            submit: 'Créer le compte',
        });

        if (!f) return;

        try {
            const res = await api.post('/api/admin/utilisateurs', toBody(f));

            await refreshRefs();
            await load();
            await showSecret({
                title: 'Compte créé',
                intro: `Identifiant : ${res.data.user.login}\nMot de passe provisoire (affiché une seule fois) :`,
                password: res.data.temporary_password,
            });
        } catch (e) { fail(e); }
    }

    async function edit(u) {
        const f = await adminForm({ title: `Modifier ${u.name}`, fields: userFields(u) });

        if (!f) return;

        try {
            await api.put(`/api/admin/utilisateurs/${u.id}`, toBody(f));
            toast('Compte mis à jour.', 'success');
            await refreshRefs();
            await load();
        } catch (e) { fail(e); }
    }

    async function reset(u) {
        const ok = await confirmDialog({
            title: 'Réinitialiser le mot de passe',
            message: `Un nouveau mot de passe provisoire sera généré pour ${u.name}. Ses sessions ouvertes seront fermées.`,
            confirm: 'Réinitialiser',
        });

        if (!ok) return;

        try {
            const res = await api.post(`/api/admin/utilisateurs/${u.id}/mot-de-passe`);

            await showSecret({
                title: 'Mot de passe réinitialisé',
                intro: `Identifiant : ${u.login}\nMot de passe provisoire (affiché une seule fois) :`,
                password: res.data.temporary_password,
            });
            await load();
        } catch (e) { fail(e); }
    }

    async function toggle(u) {
        const activate = u.status.value !== 'active';
        const ok = await confirmDialog({
            title: activate ? 'Réactiver le compte' : 'Désactiver le compte',
            message: activate
                ? `${u.name} pourra de nouveau se connecter.`
                : `${u.name} ne pourra plus se connecter et ses sessions seront fermées. Les tâches ouvertes ne sont pas modifiées.`,
            confirm: activate ? 'Réactiver' : 'Désactiver',
            danger: !activate,
        });

        if (!ok) return;

        try {
            const res = await api.post(`/api/admin/utilisateurs/${u.id}/statut`, { status: activate ? 'active' : 'disabled' });
            const open = res.data.open_tasks;

            await load();

            if (open && (open.assigned || open.requested || open.to_evaluate)) {
                await confirmDialog({
                    title: 'Tâches à traiter',
                    message: `${open.assigned} tâche(s) confiée(s) à ${u.name} sont encore ouvertes (à réattribuer).\n${open.requested} tâche(s) qu'il a demandée(s) sont encore ouvertes.\n${open.to_evaluate} tâche(s) terminée(s) attendent son évaluation.`,
                    confirm: 'Compris',
                    cancel: 'Fermer',
                });
            }
        } catch (e) { fail(e); }
    }

    function card(u) {
        const self = u.id === me.id;
        const active = u.status.value === 'active';

        return h('div', { class: 'card' },
            h('div', { class: 'row between' },
                h('strong', {}, u.name),
                h('span', { class: `tag${active ? '' : ' danger'}` }, u.status.label)),
            h('div', { class: 'muted small' }, [u.login, u.job_title, u.service && u.service.name].filter(Boolean).join(' · ')),
            h('div', { class: 'muted small' }, `Niveau ${u.hierarchy_level}${u.manager ? ` · Responsable : ${u.manager.name}` : ''}${u.work_schedule ? ` · ${u.work_schedule.name}` : ''}`),
            h('div', {}, u.role_labels.map(l => h('span', { class: 'tag' }, l)),
                u.locked ? h('span', { class: 'tag danger' }, 'Verrouillé') : null,
                u.must_change_password ? h('span', { class: 'tag' }, 'Mot de passe à changer') : null),
            h('div', { class: 'actions' },
                h('button', { class: 'btn small', type: 'button', onclick: () => edit(u) }, 'Modifier'),
                self ? null : h('button', { class: 'btn small', type: 'button', onclick: () => reset(u) }, 'Mot de passe'),
                self ? null : h('button', { class: `btn small ${active ? 'danger-o' : 'primary'}`, type: 'button', onclick: () => toggle(u) }, active ? 'Désactiver' : 'Réactiver')));
    }

    async function load() {
        list.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));

        try {
            const res = await api.get('/api/admin/utilisateurs', { q: state.q, status: state.status });

            list.replaceChildren(...(res.data.length ? res.data.map(card) : [empty('Aucun utilisateur.')]));
        } catch (e) {
            list.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    function drawChips() {
        chips.replaceChildren(...[['active', 'Actifs'], ['inactive', 'Inactifs'], ['all', 'Tous']].map(([v, label]) =>
            h('button', { type: 'button', class: `chip${state.status === v ? ' on' : ''}`, onclick: () => { state.status = v; drawChips(); load(); } }, label)));
    }

    search.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => { state.q = search.value.trim(); load(); }, 350);
    });

    addUser.addEventListener('click', create);
    addService.addEventListener('click', async () => {
        const f = await adminForm({
            title: 'Nouveau service',
            fields: [{ name: 'name', label: 'Nom du service', required: true, maxlength: 100 }, { name: 'code', label: 'Code court (facultatif)', maxlength: 20 }],
        });

        if (!f) return;

        try {
            await api.post('/api/admin/services', f);
            await refreshRefs();
            toast('Service créé.', 'success');
        } catch (e) { fail(e); }
    });

    drawChips();
    root.replaceChildren(h('div', { class: 'row' }, addUser, addService), h('div', { style: 'height:10px' }), search, chips, list);
    await load();

    return { refresh: load, destroy: () => clearTimeout(timer) };
}

// ------------------------------------------------------------------ Horaires

function scheduleGrid(days) {
    const byDay = Object.fromEntries((days || []).map(d => [d.weekday, d]));

    const rows = WEEKDAYS.map(([weekday, name]) => {
        const d = byDay[weekday] || { is_working: weekday <= 5, start_time: '08:00', end_time: '17:00', break_start: '12:00', break_end: '13:00' };
        const work = h('input', { type: 'checkbox', checked: !!d.is_working });
        const inputs = ['start_time', 'end_time', 'break_start', 'break_end'].map(key => {
            const input = h('input', { type: 'time' });

            input.value = d[key] || '';

            return input;
        });
        const labels = ['Début', 'Fin', 'Pause de', 'Pause à'];
        const grid = h('div', { class: 'grid2' }, inputs.map((input, i) => h('div', { class: 'field' }, h('label', {}, labels[i]), input)));
        const sync = () => { grid.hidden = !work.checked; };

        work.addEventListener('change', sync);
        sync();

        return {
            weekday,
            el: h('div', { class: 'card' }, h('label', { class: 'check' }, work, h('strong', {}, name)), grid),
            get: () => ({
                weekday,
                is_working: work.checked,
                start_time: work.checked ? inputs[0].value || null : null,
                end_time: work.checked ? inputs[1].value || null : null,
                break_start: work.checked ? inputs[2].value || null : null,
                break_end: work.checked ? inputs[3].value || null : null,
            }),
        };
    });

    return { node: h('div', {}, rows.map(r => r.el)), get: () => rows.map(r => r.get()) };
}

function scheduleSummary(s) {
    const working = s.days.filter(d => d.is_working);

    if (!working.length) return 'Aucun jour travaillé';

    const signature = d => `${d.start_time}-${d.end_time}-${d.break_start || ''}-${d.break_end || ''}`;
    const same = working.every(d => signature(d) === signature(working[0]));
    const names = working.map(d => SHORT[d.weekday]).join(', ');

    if (!same) return `${names} · horaires variables selon les jours`;

    const first = working[0];

    return `${names} · ${first.start_time}–${first.end_time}${first.break_start ? ` · pause ${first.break_start}–${first.break_end}` : ''}`;
}

async function schedulesSection(root) {
    const list = h('div', {});
    const add = h('button', { class: 'btn primary small', type: 'button' }, 'Nouvel horaire');

    async function open(s) {
        const grid = scheduleGrid(s ? s.days : null);
        const f = await adminForm({
            title: s ? `Modifier « ${s.name} »` : 'Nouvel horaire',
            fields: [
                { name: 'name', label: 'Nom', required: true, maxlength: 100, value: s ? s.name : '' },
                { name: 'days', type: 'custom', node: grid.node, get: grid.get },
            ],
        });

        if (!f) return;

        try {
            if (s) await api.put(`/api/admin/horaires/${s.id}`, f);
            else await api.post('/api/admin/horaires', f);

            toast('Horaire enregistré.', 'success');
            await load();
        } catch (e) { fail(e); }
    }

    async function remove(s) {
        const ok = await confirmDialog({ title: 'Supprimer l\'horaire', message: `Supprimer « ${s.name} » ?`, confirm: 'Supprimer', danger: true });

        if (!ok) return;

        try {
            await api.del(`/api/admin/horaires/${s.id}`);
            toast('Horaire supprimé.', 'success');
            await load();
        } catch (e) { fail(e); }
    }

    async function load() {
        try {
            const res = await api.get('/api/admin/horaires');

            list.replaceChildren(...(res.data.length ? res.data.map(s => h('div', { class: 'card' },
                h('div', { class: 'row between' }, h('strong', {}, s.name), h('span', { class: 'tag' }, `${s.users_count} personne(s)`)),
                h('div', { class: 'muted small' }, scheduleSummary(s)),
                h('div', { class: 'actions' },
                    h('button', { class: 'btn small', type: 'button', onclick: () => open(s) }, 'Modifier'),
                    h('button', { class: 'btn small danger-o', type: 'button', onclick: () => remove(s) }, 'Supprimer')))) : [empty('Aucun horaire.')]));
        } catch (e) {
            list.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    add.addEventListener('click', () => open(null));
    root.replaceChildren(h('div', { class: 'row' }, add), h('div', { style: 'height:10px' }), list);
    await load();

    return { refresh: load };
}

// ------------------------------------------------------------------ Congés et absences

async function absencesSection(root) {
    const refs = (await api.get('/api/admin/references')).data;
    const list = h('div', {});
    const add = h('button', { class: 'btn primary small', type: 'button' }, 'Enregistrer une absence');
    const TYPES = [['leave', 'Congé'], ['absence', 'Absence'], ['rest', 'Repos'], ['other', 'Autre']];

    async function create() {
        const today = todayKey();
        const f = await adminForm({
            title: 'Congé ou absence',
            intro: 'Laissez les heures vides pour des journées entières.',
            fields: [
                { name: 'user_id', label: 'Collaborateur', type: 'select', required: true, options: refs.users.map(u => ({ value: u.id, label: u.name })) },
                { name: 'type', label: 'Type', type: 'select', required: true, options: TYPES.map(([value, label]) => ({ value, label })), value: 'leave' },
                { name: 'start_date', label: 'Du', type: 'date', required: true, value: today },
                { name: 'start_time', label: 'Heure de début (facultatif)', type: 'time' },
                { name: 'end_date', label: 'Au (inclus)', type: 'date', required: true, value: today },
                { name: 'end_time', label: 'Heure de fin (facultatif)', type: 'time' },
                { name: 'reason', label: 'Motif (facultatif)', type: 'textarea', maxlength: 500 },
            ],
        });

        if (!f) return;

        const starts = `${f.start_date} ${f.start_time || '00:00'}`;
        const ends = f.end_time ? `${f.end_date} ${f.end_time}` : `${addDay(f.end_date)} 00:00`;

        try {
            const res = await api.post('/api/admin/absences', { user_id: Number(f.user_id), type: f.type, starts_at: starts, ends_at: ends, reason: f.reason });

            toast('Absence enregistrée.', 'success');
            await load();

            if (res.data.affected_tasks) {
                await confirmDialog({
                    title: 'Tâches concernées',
                    message: `${res.data.affected_tasks} tâche(s) planifiée(s) sur cette période. Leurs demandeurs ont été prévenus et peuvent les replanifier ou les réattribuer.`,
                    confirm: 'Compris',
                    cancel: 'Fermer',
                });
            }
        } catch (e) { fail(e); }
    }

    async function remove(a) {
        const ok = await confirmDialog({ title: 'Supprimer', message: `Supprimer cette absence de ${a.user.name} ?`, confirm: 'Supprimer', danger: true });

        if (!ok) return;

        try {
            await api.del(`/api/admin/absences/${a.id}`);
            await load();
        } catch (e) { fail(e); }
    }

    async function load() {
        try {
            const res = await api.get('/api/admin/absences');

            list.replaceChildren(...(res.data.length ? res.data.map(a => h('div', { class: 'card' },
                h('div', { class: 'row between' }, h('strong', {}, a.user.name), h('span', { class: 'tag' }, a.type.label)),
                h('div', { class: 'muted small' }, `${dt(a.starts_at)} → ${dt(minusMinute(a.ends_at))}`),
                a.reason ? h('div', { class: 'small pre' }, a.reason) : null,
                h('div', { class: 'actions' }, h('button', { class: 'btn small danger-o', type: 'button', onclick: () => remove(a) }, 'Supprimer')))) : [empty('Aucune absence enregistrée.')]));
        } catch (e) {
            list.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    add.addEventListener('click', create);
    root.replaceChildren(h('div', { class: 'row' }, add), h('div', { style: 'height:10px' }), list);
    await load();

    return { refresh: load };
}

// ------------------------------------------------------------------ Jours fériés

async function holidaysSection(root) {
    let year = Number(todayKey().slice(0, 4));
    const list = h('div', {});
    const chips = h('div', { class: 'chips' });
    const add = h('button', { class: 'btn primary small', type: 'button' }, 'Ajouter un jour férié');

    async function create() {
        const f = await adminForm({
            title: 'Jour férié',
            fields: [
                { name: 'date', label: 'Date', type: 'date', required: true, value: `${year}-01-01` },
                { name: 'name', label: 'Nom', required: true, maxlength: 150 },
                { name: 'is_recurring', label: 'Chaque année à la même date', type: 'checkbox', value: true, help: 'Décochez pour les fêtes mobiles (Pâques, Ascension, fêtes musulmanes…) : ajoutez-les chaque année.' },
            ],
        });

        if (!f) return;

        try {
            await api.post('/api/admin/feries', f);
            toast('Jour férié ajouté.', 'success');
            await load();
        } catch (e) { fail(e); }
    }

    async function remove(item) {
        const ok = await confirmDialog({ title: 'Supprimer', message: `Supprimer « ${item.name} » (${fmtLong(item.date)}) ?`, confirm: 'Supprimer', danger: true });

        if (!ok) return;

        try {
            await api.del(`/api/admin/feries/${item.id}`);
            await load();
        } catch (e) { fail(e); }
    }

    const line = (item, recurring) => h('div', { class: 'card' },
        h('div', { class: 'row between' },
            h('strong', {}, item.name),
            h('button', { class: 'btn small danger-o', type: 'button', onclick: () => remove(item) }, 'Supprimer')),
        h('div', { class: 'muted small' }, recurring ? `${fmtShort(item.date)} (chaque année)` : fmtLong(item.date)));

    function drawChips() {
        const base = Number(todayKey().slice(0, 4));

        chips.replaceChildren(...[base - 1, base, base + 1, base + 2].map(y =>
            h('button', { type: 'button', class: `chip${year === y ? ' on' : ''}`, onclick: () => { year = y; drawChips(); load(); } }, String(y))));
    }

    async function load() {
        try {
            const res = (await api.get('/api/admin/feries', { year })).data;

            list.replaceChildren(
                h('h3', {}, 'Fixes chaque année'),
                ...(res.recurring.length ? res.recurring.map(i => line(i, true)) : [empty('Aucun.')]),
                h('h3', {}, `Ponctuels en ${res.year}`),
                ...(res.oneoff.length ? res.oneoff.map(i => line(i, false)) : [empty('Aucun.')]),
            );
        } catch (e) {
            list.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    add.addEventListener('click', create);
    drawChips();
    root.replaceChildren(h('div', { class: 'row' }, add), h('div', { style: 'height:10px' }), chips, list);
    await load();

    return { refresh: load };
}

// ------------------------------------------------------------------ Catégories

async function categoriesSection(root) {
    const list = h('div', {});
    const add = h('button', { class: 'btn primary small', type: 'button' }, 'Nouvelle catégorie');

    async function save(c) {
        const f = await adminForm({
            title: c ? 'Renommer la catégorie' : 'Nouvelle catégorie',
            fields: [{ name: 'name', label: 'Nom', required: true, maxlength: 100, value: c ? c.name : '' }],
        });

        if (!f) return;

        try {
            if (c) await api.put(`/api/admin/categories/${c.id}`, f);
            else await api.post('/api/admin/categories', f);

            await load();
        } catch (e) { fail(e); }
    }

    async function remove(c) {
        const ok = await confirmDialog({ title: 'Supprimer', message: `Supprimer la catégorie « ${c.name} » ?`, confirm: 'Supprimer', danger: true });

        if (!ok) return;

        try {
            await api.del(`/api/admin/categories/${c.id}`);
            await load();
        } catch (e) { fail(e); }
    }

    async function load() {
        try {
            const res = await api.get('/api/admin/categories');

            list.replaceChildren(...(res.data.length ? res.data.map(c => h('div', { class: 'card' },
                h('div', { class: 'row between' }, h('strong', {}, c.name), h('span', { class: 'tag' }, `${c.tasks_count} tâche(s)`)),
                h('div', { class: 'actions' },
                    h('button', { class: 'btn small', type: 'button', onclick: () => save(c) }, 'Renommer'),
                    h('button', { class: 'btn small danger-o', type: 'button', onclick: () => remove(c) }, 'Supprimer')))) : [empty('Aucune catégorie.')]));
        } catch (e) {
            list.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    add.addEventListener('click', () => save(null));
    root.replaceChildren(h('div', { class: 'row' }, add), h('div', { style: 'height:10px' }), list);
    await load();

    return { refresh: load };
}

// ------------------------------------------------------------------ Paramètres

async function settingsSection(root) {
    const res = await api.get('/api/admin/parametres');
    const getters = {};

    function control(item) {
        const help = item.help ? h('div', { class: 'muted small' }, item.help) : null;
        const label = h('label', {}, item.label);

        switch (item.type) {
            case 'bool': {
                const input = h('input', { type: 'checkbox', checked: !!item.value });

                getters[item.key] = () => input.checked;

                return h('div', { class: 'field' }, h('label', { class: 'check' }, input, item.label), help);
            }

            case 'int':
            case 'float': {
                const input = h('input', { type: 'number', min: item.min, max: item.max, step: item.type === 'float' ? 0.05 : 1, inputmode: 'decimal' });

                input.value = item.value;
                getters[item.key] = () => (input.value === '' ? null : Number(input.value));

                return h('div', { class: 'field' }, label, input, h('div', { class: 'muted small' }, `Entre ${item.min} et ${item.max} (par défaut : ${item.default}).`), help);
            }

            case 'int_list': {
                const input = h('input', { type: 'text', inputmode: 'numeric' });

                input.value = (item.value || []).join(', ');
                getters[item.key] = () => input.value.split(/[,\s;]+/).filter(Boolean).map(Number);

                return h('div', { class: 'field' }, label, input, help);
            }

            case 'time_range': {
                const from = h('input', { type: 'time' });
                const to = h('input', { type: 'time' });

                from.value = (item.value || [])[0] || '';
                to.value = (item.value || [])[1] || '';
                getters[item.key] = () => [from.value, to.value];

                return h('div', { class: 'field' }, label, h('div', { class: 'grid2' }, from, to), help);
            }

            case 'langs': {
                const boxes = [['fr', 'Français'], ['en', 'English']].map(([code, name]) =>
                    h('label', { class: 'check' }, h('input', { type: 'checkbox', value: code, checked: (item.value || []).includes(code) }), name));

                getters[item.key] = () => boxes.map(b => b.querySelector('input')).filter(i => i.checked).map(i => i.value);

                return h('div', { class: 'field' }, label, h('div', { class: 'checks' }, boxes), help);
            }

            default:
                return h('div', {});
        }
    }

    const save = h('button', { class: 'btn primary big', type: 'button' }, 'Enregistrer les paramètres');

    save.addEventListener('click', async () => {
        const values = Object.fromEntries(Object.entries(getters).map(([key, get]) => [key, get()]));

        save.disabled = true;

        try {
            const out = await api.put('/api/admin/parametres', { values });

            toast(out.data.changed.length ? `${out.data.changed.length} paramètre(s) modifié(s).` : 'Aucun changement.', 'success');
        } catch (e) {
            fail(e);
        } finally {
            save.disabled = false;
        }
    });

    root.replaceChildren(
        ...res.data.map(g => h('section', { class: 'card form' }, h('strong', {}, g.group), h('div', { style: 'height:8px' }), g.items.map(control))),
        save,
        h('p', { class: 'muted small' }, 'Les modifications s\'appliquent immédiatement. Chaque changement est enregistré dans le journal d\'audit.'),
    );

    return null;
}