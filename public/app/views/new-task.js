import { api } from 'api';
import { h, icon, toast, withPlanning, confirmDialog, dt, PRIORITIES, TZ } from 'ui';
import { canRecord, startRecording, audioForm } from 'voice';

const FREQS = [
    ['daily', 'Tous les jours'],
    ['selected_weekdays', 'Certains jours de la semaine'],
    ['weekly', 'Chaque semaine (même jour)'],
    ['biweekly', 'Toutes les deux semaines'],
    ['monthly', 'Chaque mois (même jour)'],
];

const WEEKDAYS = [[1, 'Lun'], [2, 'Mar'], [3, 'Mer'], [4, 'Jeu'], [5, 'Ven'], [6, 'Sam'], [7, 'Dim']];

const SKIP_REASONS = {
    non_working_day: 'jour non travaillé ou férié',
    planning_conflict: 'conflit de planning',
    assignee_unavailable: 'collaborateur en congé ou absent',
    invalid_or_past: 'date passée ou invalide',
};

// Champ incertain signalé par le serveur → champs du formulaire à surligner
const FIELDS_OF = {
    assignee: ['assignee_id'],
    planning: ['planning_mode', 'start_date', 'start_time', 'due_date', 'due_time'],
    start_time: ['start_date', 'start_time'],
    duration: ['duration'],
    due_time: ['due_date', 'due_time'],
    shared_with: ['shared_with'],
    visibility: ['visibility'],
    recurrence: ['frequency', 'weekdays', 'repeat'],
};

const clock = s => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
const todayLocal = () => new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());

const blank = (today = '') => ({
    title: '', description: '', assignee_id: '', category_id: '', planning_mode: 'fixed_slot',
    start_date: today, start_time: '', duration: 60, due_date: '', due_time: '',
    priority: 'normal', location: '', client_reference: '',
    visibility: 'normal', shared_with: [],
    repeat: false, frequency: 'weekly', weekdays: [], until: '',
});

// ------------------------------------------------------------------ Conversions

/** Champs extraits par le serveur (voix) → valeurs du formulaire. Rien n'est inventé. */
function payloadToState(p, hints = {}) {
    const s = {};
    const put = (key, value) => { if (value !== undefined && value !== null && value !== '') s[key] = value; };

    put('title', p.title);
    put('description', p.description);
    put('location', p.location);
    put('client_reference', p.client_reference);
    put('priority', p.priority);
    put('visibility', p.visibility);
    put('planning_mode', p.planning_mode);

    if (p.assignee_id) s.assignee_id = String(p.assignee_id);
    if (p.category_id) s.category_id = String(p.category_id);
    if (Array.isArray(p.shared_with)) s.shared_with = p.shared_with.map(String);

    if (p.planned_start_at) {
        const [date, time] = p.planned_start_at.split(' ');

        s.start_date = date;
        s.start_time = time;

        if (p.planned_end_at) {
            const minutes = Math.round(
                (new Date(p.planned_end_at.replace(' ', 'T')) - new Date(p.planned_start_at.replace(' ', 'T'))) / 60000,
            );

            if (minutes > 0) s.duration = minutes;
        }
    } else if (hints.date) {
        s.start_date = hints.date; // jour connu, heure à préciser
    }

    if (p.duration_minutes) s.duration = p.duration_minutes;
    else if (hints.duration_minutes) s.duration = hints.duration_minutes;

    if (p.due_at) {
        const [date, time] = p.due_at.split(' ');

        s.due_date = date;
        s.due_time = time;
    } else if (hints.due_date) {
        s.due_date = hints.due_date;
    }

    const r = p.recurrence || hints.recurrence;

    if (r) {
        s.repeat = true;
        s.planning_mode = 'fixed_slot';
        put('frequency', r.frequency);
        s.weekdays = (r.weekdays || []).map(String);
        s.until = r.ends_on || '';

        if (r.starts_on) s.start_date = r.starts_on;
        if (r.start_time) s.start_time = r.start_time;
        if (r.duration_minutes) s.duration = r.duration_minutes;
    }

    return s;
}

function validate(s) {
    if (!s.title.trim()) return 'Indiquez un titre.';
    if (!s.assignee_id) return 'Choisissez la personne qui réalisera la tâche.';

    if (s.planning_mode === 'fixed_slot') {
        if (!s.start_date) return 'Indiquez le jour.';
        if (!s.start_time) return 'Indiquez l\'heure de début.';
        if (!(Number(s.duration) >= 5)) return 'Indiquez une durée d\'au moins 5 minutes.';
    } else if (!s.due_date || !s.due_time) {
        return 'Indiquez le jour et l\'heure de l\'échéance.';
    }

    if (s.repeat) {
        if (s.frequency === 'selected_weekdays' && !s.weekdays.length) return 'Choisissez au moins un jour de la semaine.';
        if (s.until && s.until < s.start_date) return 'La fin de la répétition doit être après le premier jour.';
    }

    return null;
}

function toBody(s) {
    const body = {
        title: s.title.trim(),
        description: s.description.trim() || null,
        assignee_id: Number(s.assignee_id),
        category_id: s.category_id ? Number(s.category_id) : null,
        planning_mode: s.planning_mode,
        priority: s.priority,
        location: s.location.trim() || null,
        client_reference: s.client_reference.trim() || null,
        visibility: s.visibility,
        shared_with: s.visibility === 'confidential' ? s.shared_with.map(Number) : [],
    };

    if (s.planning_mode === 'fixed_slot') {
        body.planned_start_at = `${s.start_date} ${s.start_time}`;
        body.duration_minutes = Number(s.duration);
    } else {
        body.due_at = `${s.due_date} ${s.due_time}`;
    }

    return Object.fromEntries(Object.entries(body).filter(([, v]) => v !== null));
}

function toRecurrence(s) {
    if (!s.repeat) return null;

    return {
        frequency: s.frequency,
        weekdays: s.weekdays.map(Number),
        starts_on: s.start_date,
        ends_on: s.until || null,
        start_time: s.start_time,
        duration_minutes: Number(s.duration),
    };
}

function previewNodes(d) {
    const out = [];
    const p = d.planning;
    const range = i => `${dt(i.starts_at)} → ${dt(i.ends_at)}`;

    if (p) {
        (p.absences || []).forEach(a => out.push(h('div', { class: 'alert danger small' }, `${a.label} : ${range(a)}`)));
        (p.task_conflicts || []).forEach(c => out.push(h('div', { class: 'alert danger small' }, `Chevauche une autre tâche (${range(c)})`)));
        (p.event_conflicts || []).forEach(c => out.push(h('div', { class: 'alert danger small' }, `Chevauche un événement (${range(c)})`)));
        (p.warnings || []).forEach(w => out.push(h('div', { class: 'alert small' }, w.message)));

        if (!out.length) out.push(h('div', { class: 'muted small' }, 'Créneau libre.'));
    }

    out.push(h('div', { class: 'muted small' }, d.requires_acceptance
        ? 'L\'exécutant devra accepter la tâche.'
        : 'Tâche personnelle : elle est planifiée directement.'));

    return out;
}

// ------------------------------------------------------------------ Formulaire

function buildForm({ assignees, sharers, categories, initial, onChange }) {
    const state = { ...initial };
    const controls = {};
    const wraps = {};
    const hooks = {};

    const changed = () => onChange && onChange(state);

    const field = (name, label, input, help = null) => {
        const el = h('div', { class: 'field', 'data-field': name },
            label ? h('label', {}, label) : null, input, help ? h('div', { class: 'muted small' }, help) : null);

        wraps[name] = el;

        return el;
    };

    function make(name, label, tag, props = {}, opts = {}) {
        const el = h(tag, props, ...(opts.children || []));
        const eventName = tag === 'select' ? 'change' : 'input';

        el.value = state[name] ?? '';
        el.addEventListener(eventName, () => {
            state[name] = el.value;

            if (hooks[name]) hooks[name]();

            changed();
        });
        controls[name] = { el, set: v => { el.value = v ?? ''; } };

        return field(name, label, el, opts.help);
    }

    const opt = ([value, label]) => h('option', { value: String(value) }, label);

    // --- Titre, exécutant, planning
    const titleField = make('title', 'Titre *', 'input', { type: 'text', maxlength: 200, autocomplete: 'off' });

    const assigneeField = make('assignee_id', 'Pour qui *', 'select', {}, {
        children: [
            opt(['', 'Choisir…']),
            ...assignees.map(u => opt([u.id, (u.is_me ? 'Moi — ' : '') + u.name + (u.job_title ? ` (${u.job_title})` : '')])),
        ],
    });

    hooks.planning_mode = () => refresh();

    const planField = make('planning_mode', 'Planification', 'select', {}, {
        children: [opt(['fixed_slot', 'Créneau fixe (jour, heure, durée)']), opt(['deadline', 'Échéance (à faire avant…)'])],
    });

    const slotBlock = h('div', {},
        h('div', { class: 'grid2' },
            make('start_date', 'Jour *', 'input', { type: 'date' }),
            make('start_time', 'Heure de début *', 'input', { type: 'time' })),
        make('duration', 'Durée (minutes) *', 'input', { type: 'number', min: 5, max: 1440, step: 5, inputmode: 'numeric' }));

    const dueBlock = h('div', {},
        h('div', { class: 'grid2' },
            make('due_date', 'Jour de l\'échéance *', 'input', { type: 'date' }),
            make('due_time', 'Heure *', 'input', { type: 'time' })));

    const previewBox = h('div', { class: 'preview', 'aria-live': 'polite' });

    const priorityField = make('priority', 'Priorité', 'select', {}, { children: PRIORITIES.map(opt) });
    const categoryField = make('category_id', 'Catégorie', 'select', {}, {
        children: [opt(['', 'Aucune']), ...categories.map(c => opt([c.id, c.name]))],
    });
    const descriptionField = make('description', 'Description', 'textarea', { rows: 3, maxlength: 5000 });

    // --- Plus d'options
    const locationField = make('location', 'Lieu', 'input', { type: 'text', maxlength: 255 });
    const referenceField = make('client_reference', 'Référence dossier / client', 'input', { type: 'text', maxlength: 255 });

    const confidential = h('input', { type: 'checkbox' });

    confidential.addEventListener('change', () => {
        state.visibility = confidential.checked ? 'confidential' : 'normal';
        refresh();
        changed();
    });
    controls.visibility = {
        set: v => { state.visibility = v || 'normal'; confidential.checked = state.visibility === 'confidential'; },
    };
    const visibilityField = field('visibility', null,
        h('label', { class: 'check' }, confidential, 'Tâche confidentielle (visible seulement par vous, l\'exécutant et les personnes choisies)'));

    const shareBoxes = sharers.map(u => ({ id: String(u.id), label: u.name, input: h('input', { type: 'checkbox' }) }));

    shareBoxes.forEach(b => b.input.addEventListener('change', () => {
        state.shared_with = shareBoxes.filter(x => x.input.checked).map(x => x.id);
        changed();
    }));
    controls.shared_with = {
        set: v => {
            const ids = (v || []).map(String);

            state.shared_with = ids;
            shareBoxes.forEach(b => { b.input.checked = ids.includes(b.id); });
        },
    };
    const sharedField = field('shared_with', 'Partager avec',
        h('div', { class: 'checks' }, shareBoxes.map(b => h('label', { class: 'check' }, b.input, b.label))));

    // --- Répétition
    const repeatCb = h('input', { type: 'checkbox' });

    repeatCb.addEventListener('change', () => {
        state.repeat = repeatCb.checked;

        if (state.repeat) {
            state.planning_mode = 'fixed_slot';
            controls.planning_mode.set('fixed_slot');
        }

        refresh();
        changed();
    });
    controls.repeat = { set: v => { state.repeat = !!v; repeatCb.checked = state.repeat; } };
    const repeatField = field('repeat', null, h('label', { class: 'check' }, repeatCb, 'Répéter cette tâche (exige un créneau fixe)'));

    hooks.frequency = () => {
        if (state.frequency !== 'selected_weekdays') {
            state.weekdays = [];
            controls.weekdays.set([]);
        }

        refresh();
    };

    const frequencyField = make('frequency', 'Rythme', 'select', {}, { children: FREQS.map(opt) });

    const dayButtons = WEEKDAYS.map(([value, label]) => h('button', { type: 'button', class: 'chip', 'data-day': String(value) }, label));

    const drawDays = () => dayButtons.forEach(b => b.classList.toggle('on', state.weekdays.includes(b.dataset.day)));

    dayButtons.forEach(b => b.addEventListener('click', () => {
        const day = b.dataset.day;

        state.weekdays = state.weekdays.includes(day) ? state.weekdays.filter(x => x !== day) : [...state.weekdays, day];
        drawDays();
        changed();
    }));
    controls.weekdays = { set: v => { state.weekdays = (v || []).map(String); drawDays(); } };
    const weekdaysField = field('weekdays', 'Jours', h('div', { class: 'weekdays' }, dayButtons));

    const untilField = make('until', 'Jusqu\'au (facultatif)', 'input', { type: 'date' });

    const repeatBlock = h('div', { class: 'card' }, frequencyField, weekdaysField, untilField);

    const advanced = h('details', { class: 'card' }, h('summary', {}, 'Plus d\'options'),
        locationField, referenceField, visibilityField, sharedField, repeatField, repeatBlock);

    const el = h('div', { class: 'form' },
        titleField, assigneeField, planField, slotBlock, dueBlock, previewBox, priorityField, categoryField, descriptionField, advanced);

    function refresh() {
        const fixed = state.planning_mode === 'fixed_slot';

        slotBlock.hidden = !fixed;
        dueBlock.hidden = fixed;
        controls.planning_mode.el.disabled = state.repeat;
        repeatBlock.hidden = !state.repeat;
        wraps.weekdays.hidden = state.frequency !== 'selected_weekdays';
        wraps.shared_with.hidden = state.visibility !== 'confidential';
    }

    function set(patch) {
        for (const [key, value] of Object.entries(patch)) {
            state[key] = value;

            if (controls[key]) controls[key].set(value);
        }

        if (state.repeat && state.planning_mode !== 'fixed_slot') {
            state.planning_mode = 'fixed_slot';
            controls.planning_mode.set('fixed_slot');
        }

        refresh();
        changed();
    }

    function mark(codes = []) {
        Object.values(wraps).forEach(w => w.classList.remove('uncertain'));
        codes.flatMap(c => FIELDS_OF[c] || []).forEach(name => wraps[name] && wraps[name].classList.add('uncertain'));

        if (codes.some(c => ['shared_with', 'visibility', 'recurrence'].includes(c))) advanced.open = true;
    }

    set(initial);

    return { el, state, set, mark, previewBox };
}

// ------------------------------------------------------------------ Page

export async function render(root, params, ctx) {
    ctx.setTitle('Nouvelle tâche', '#/');

    const me = ctx.user;
    const maxSeconds = (me.voice && me.voice.max_seconds) || 60;
    const languages = (me.voice && me.voice.languages) || ['fr'];

    const [assignRes, shareRes, categoryRes] = await Promise.all([
        api.get('/api/utilisateurs', { usage: 'assign' }),
        api.get('/api/utilisateurs', { usage: 'share' }),
        api.get('/api/categories').catch(() => ({ data: [] })),
    ]);

    ctx.cached(assignRes.cached);

    const assignees = assignRes.data.map(u => ({ ...u, is_me: u.id === me.id }));
const today = todayLocal();

let previewTimer = null;
let previewSeq = 0;

const form = buildForm({
    assignees,
    sharers: shareRes.data,
    categories: categoryRes.data,
    initial: blank(today),
    onChange: schedulePreview,
});

    let mode = 'keyboard';
    let lang = languages[0] || 'fr';
    let voice = { id: null, text: '', prev: null, payload: null, resp: null, uncertain: [] };
    let session = null;
    let answer = null;
    let analyzingTimer = null;
    let submitting = false;

    const refs = { textarea: null, questions: null };

    // ---- Structure de la page
    const btnVoice = h('button', { type: 'button' }, 'Dicter');
    const btnKeyboard = h('button', { type: 'button' }, 'Écrire');
    const stage = h('div', {});
    const submitBtn = h('button', { type: 'button', class: 'btn primary big' }, 'Créer la tâche');
    const abandonBtn = h('button', { type: 'button', class: 'btn big', hidden: true }, 'Abandonner');
    const formBox = h('div', {}, form.el, abandonBtn, submitBtn);

    root.replaceChildren(h('div', { class: 'seg' }, btnVoice, btnKeyboard), stage, formBox);

    // ---- Aperçu du planning
    function schedulePreview() {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(runPreview, 600);
    }

    async function runPreview() {
        const s = form.state;
        const box = form.previewBox;

        if (s.planning_mode !== 'fixed_slot' || !s.assignee_id || !s.start_date || !s.start_time || !(Number(s.duration) >= 5)) {
            previewSeq += 1;
            box.replaceChildren();

            return;
        }

        const seq = ++previewSeq;

        try {
            const res = await api.post('/api/taches/apercu', { ...toBody(s), title: s.title.trim() || 'Aperçu' });

            if (seq === previewSeq) box.replaceChildren(...previewNodes(res.data));
        } catch (e) {
            if (seq !== previewSeq) return;

            box.replaceChildren(e.status === 422 ? h('div', { class: 'alert small' }, e.message) : '');
        }
    }

    // ---- Création
    async function skippedDialog(skipped) {
        if (!skipped.length) return;

        const lines = skipped.slice(0, 15).map(x => `• ${x.date} : ${SKIP_REASONS[x.reason] || x.reason}`);
        const more = skipped.length > 15 ? `\n… et ${skipped.length - 15} autre(s).` : '';

        await confirmDialog({
            title: `${skipped.length} occurrence(s) non planifiée(s)`,
            message: lines.join('\n') + more,
            confirm: 'Compris',
            cancel: 'Fermer',
        });
    }

    async function submit() {
        if (submitting) return;

        const message = validate(form.state);

        if (message) {
            toast(message, 'error');

            return;
        }

        const body = toBody(form.state);
        const recurrence = toRecurrence(form.state);

        submitting = true;
        submitBtn.disabled = true;

        try {
            const res = await withPlanning(opts => (voice.id
                ? api.post(`/voix/${voice.id}/confirmer`, { task: body, recurrence, ...opts })
                : api.post('/api/taches', { ...body, ...(recurrence ? { recurrence } : {}), ...opts })));

            if (!res) return; // l'utilisateur a renoncé

            const d = res.data || res;

            voice.id = null; // la dictée est consommée : rien à abandonner en quittant la page

            if (d.rule_id !== undefined) {
                toast(`Série créée : ${d.created} occurrence(s).`, 'success');
                await skippedDialog(d.skipped || []);
                location.hash = `#/tache/${d.first_task_id}`;
            } else {
                toast('Tâche créée.', 'success');
                location.hash = `#/tache/${d.id || d.task_id}`;
            }
        } catch (e) {
            toast(e.message || 'Création impossible.', 'error');
        } finally {
            submitting = false;
            submitBtn.disabled = false;
        }
    }

    submitBtn.addEventListener('click', submit);

    // ---- Dictée : états de l'écran
    function clearTimers() {
        clearInterval(analyzingTimer);
        analyzingTimer = null;
    }

    function drawIdle(error = null) {
        clearTimers();

        const langChips = languages.length > 1
            ? h('div', { class: 'chip-row', style: 'justify-content:center' }, languages.map(l => h('button', {
                type: 'button',
                class: `chip${lang === l ? ' on' : ''}`,
                onclick: () => { lang = l; drawIdle(error); },
            }, l === 'fr' ? 'Français' : l === 'en' ? 'English' : l)))
            : null;

        stage.replaceChildren(
            error ? h('div', { class: 'alert danger' }, error) : null,
            h('div', { class: 'card voice-idle' },
                canRecord()
                    ? [
                        h('button', { class: 'mic-btn', type: 'button', 'aria-label': 'Démarrer la dictée', onclick: startDictation }, icon('mic', 40)),
                        h('p', { class: 'strong' }, 'Appuyez et décrivez la tâche'),
                        h('p', { class: 'muted small' }, 'Dites qui, quoi, quand et la durée. Par exemple : « Marie, prépare le dossier Mbalmayo jeudi à 14 heures pendant une heure, c\'est urgent. »'),
                        langChips,
                        h('p', { class: 'muted small' }, `Durée maximale : ${maxSeconds} secondes.`),
                    ]
                    : [
                        h('div', { class: 'alert' }, window.isSecureContext
                            ? 'La dictée n\'est pas disponible sur ce navigateur.'
                            : 'La dictée exige une connexion sécurisée (HTTPS).'),
                        h('button', { class: 'btn primary', type: 'button', onclick: () => setMode('keyboard') }, 'Remplir au clavier'),
                    ]),
        );
    }

    function drawRecording(timerEl) {
        stage.replaceChildren(h('div', { class: 'card voice-idle' },
            h('button', { class: 'mic-btn rec', type: 'button', 'aria-label': 'Terminer la dictée', onclick: () => session && session.stop() }, icon('mic', 40)),
            timerEl,
            h('p', { class: 'muted small' }, 'Parlez, puis appuyez pour terminer.'),
            h('button', { class: 'btn small', type: 'button', onclick: () => session && session.cancel() }, 'Annuler')));
    }

    function drawAnalyzing() {
        const label = h('p', { class: 'muted small' }, 'Analyse en cours…');
        let seconds = 0;

        clearTimers();
        analyzingTimer = setInterval(() => {
            seconds += 1;
            label.textContent = `Analyse en cours… ${seconds} s (cela peut prendre jusqu'à une minute)`;
        }, 1000);

        stage.replaceChildren(h('div', { class: 'card voice-wait' }, h('div', { class: 'spinner' }), label));
    }

    async function startDictation() {
        const timerEl = h('div', { class: 'rec-timer' }, '0:00');

        try {
            session = await startRecording({ maxSeconds, onTick: s => { timerEl.textContent = clock(s); } });
        } catch {
            toast('Micro refusé ou indisponible : autorisez le micro dans le navigateur.', 'error');

            return;
        }

        drawRecording(timerEl);

        const blob = await session.finished;

        session = null;

        if (!blob) {
            drawIdle();

            return;
        }

        await analyze(blob);
    }

    async function analyze(blob) {
        if (blob.size < 2000) {
            drawIdle('Enregistrement trop court. Réessayez en parlant plus longtemps.');

            return;
        }

        drawAnalyzing();

        try {
            const res = await api.post('/voix/transcrire', audioForm(blob, { language: lang }));

            clearTimers();
            applyServer(res, false);
            drawReview(res);
            formBox.hidden = false;
            abandonBtn.hidden = false;
            submitBtn.scrollIntoView({ block: 'nearest' });
        } catch (e) {
            drawIdle(e.message);
        }
    }

    // ---- Dictée : résultat et compléments
    function applyServer(resp, complement) {
        const next = payloadToState(resp.payload || {}, resp.hints || {});

        voice.id = resp.id;
        voice.text = resp.final_text || resp.transcript || voice.text;
        voice.payload = resp.payload || {};
        voice.resp = resp;
        voice.uncertain = [...(resp.uncertain_fields || [])];

        if (!complement || !voice.prev) {
            form.set({ ...blank(''), ...next });
        } else {
            // Seuls les champs modifiés par le serveur sont mis à jour : les corrections manuelles restent
            const patch = {};

            for (const key of Object.keys(next)) {
                if (JSON.stringify(next[key]) !== JSON.stringify(voice.prev[key])) patch[key] = next[key];
            }

            form.set(patch);
        }

        voice.prev = next;
        form.mark(voice.uncertain);

        if (refs.questions) renderQuestions();
    }

    function drawReview(resp) {
        refs.textarea = h('textarea', { rows: 3, maxlength: 3000 });
        refs.textarea.value = voice.text;
        refs.questions = h('div', { class: 'card' });

        const reanalyze = h('button', { class: 'btn small', type: 'button' }, 'Réanalyser ce texte');
        const redo = h('button', { class: 'btn small', type: 'button' }, 'Refaire la dictée');

        reanalyze.addEventListener('click', async () => {
            const text = refs.textarea.value.trim();

            if (text.length < 3) return;

            reanalyze.disabled = true;

            try {
                applyServer(await api.post(`/voix/${voice.id}/extraire`, { text }), false);
                toast('Texte réanalysé : les champs ont été mis à jour.', 'success');
            } catch (e) {
                toast(e.message, 'error');
            } finally {
                reanalyze.disabled = false;
            }
        });

        redo.addEventListener('click', restartDictation);

        stage.replaceChildren(
            h('div', { class: 'card' },
                h('strong', {}, 'Ce que j\'ai compris'),
                h('div', { class: 'form' }, h('div', { class: 'field' }, refs.textarea)),
                h('div', { class: 'actions', style: 'justify-content:flex-start' }, reanalyze, redo)),
            resp.extraction_failed ? h('div', { class: 'alert' }, `${resp.message || 'Analyse indisponible.'} Complétez le formulaire à la main.`) : null,
            refs.questions,
        );

        renderQuestions();
    }

    function renderQuestions() {
        const resp = voice.resp;
        const questions = resp.questions || {};
        const keys = Object.keys(questions);
        const hints = resp.hints || {};
        const nodes = [];

        if (!keys.length) {
            nodes.push(h('div', { class: 'alert info' }, 'Toutes les informations sont renseignées. Vérifiez le formulaire, puis créez la tâche.'));
        } else {
            nodes.push(h('strong', {}, 'À compléter'), h('ul', {}, keys.map(k => h('li', {}, questions[k]))));

            const input = h('input', { type: 'text', placeholder: 'ou écrivez votre réponse', maxlength: 500 });
            const send = h('button', { class: 'btn small', type: 'button' }, 'Envoyer');

            send.addEventListener('click', async () => {
                const text = input.value.trim();

                if (!text) return;

                send.disabled = true;
                await complete({ text });
                send.disabled = false;
                input.value = '';
            });

            const answerRow = h('div', { class: 'row' });

            if (canRecord()) {
                const rec = h('button', { class: 'btn primary small', type: 'button' }, 'Répondre à voix');

                rec.addEventListener('click', () => toggleAnswer(rec));
                answerRow.append(rec);
            }

            nodes.push(answerRow, h('div', { class: 'row', style: 'margin-top:8px' }, input, send));
        }

        // Choix de la personne quand le nom entendu est ambigu
        if (resp.assignee && ['ambiguous', 'not_found'].includes(resp.assignee.status) && keys.includes('assignee')) {
            if (resp.assignee.status === 'ambiguous') {
                nodes.push(h('p', { class: 'small', style: 'margin-top:10px' }, 'Plusieurs personnes correspondent. Qui voulez-vous dire ?'),
                    h('div', { class: 'chip-row' }, resp.assignee.candidates.map(c =>
                        h('button', { class: 'chip', type: 'button', onclick: () => chooseAssignee(c.id) }, c.name))));
            } else {
                nodes.push(h('p', { class: 'small muted' }, 'Aucun collaborateur ne correspond au nom entendu : choisissez-le dans la liste ci-dessous.'));
            }
        }

        // Personnes à qui partager, quand le nom est ambigu
        (hints.shared_pending || []).forEach(group => {
            nodes.push(h('p', { class: 'small', style: 'margin-top:10px' },
                group.status === 'ambiguous' ? `Partager avec « ${group.spoken} » : qui exactement ?` : `Personne ne correspond à « ${group.spoken} ».`),
                h('div', { class: 'chip-row' }, (group.candidates || []).map(c =>
                    h('button', { class: 'chip', type: 'button', onclick: () => chooseShared(group.spoken, c.id) }, c.name))));
        });

        if (hints.shared_names && keys.includes('visibility')) {
            nodes.push(h('p', { class: 'small muted' }, `Noms entendus pour le partage : ${hints.shared_names.join(', ')}. Cochez « Tâche confidentielle » dans « Plus d'options » pour les ajouter.`));
        }

        refs.questions.replaceChildren(...nodes);
    }

    function dropQuestion(code) {
        voice.uncertain = voice.uncertain.filter(c => c !== code);

        const questions = { ...(voice.resp.questions || {}) };

        delete questions[code];
        voice.resp = { ...voice.resp, questions };
        form.mark(voice.uncertain);
    }

    function chooseAssignee(id) {
        form.set({ assignee_id: String(id) });
        dropQuestion('assignee');
        renderQuestions();
    }

    function chooseShared(spoken, id) {
        const current = form.state.shared_with || [];

        form.set({ shared_with: [...new Set([...current, String(id)])] });

        const hints = { ...(voice.resp.hints || {}) };

        hints.shared_pending = (hints.shared_pending || []).filter(g => g.spoken !== spoken);
        voice.resp = { ...voice.resp, hints };

        if (!hints.shared_pending.length) dropQuestion('shared_with');

        renderQuestions();
    }

    async function complete(payload) {
        try {
            applyServer(await api.post(`/voix/${voice.id}/completer`, payload.audio ? audioForm(payload.audio, { language: lang }) : { text: payload.text }), true);
            toast('Complément pris en compte.', 'success');
        } catch (e) {
            toast(e.message, 'error');
        }
    }

    async function toggleAnswer(button) {
        if (answer) {
            answer.stop();

            return;
        }

        try {
            answer = await startRecording({ maxSeconds: 30, onTick: s => { button.textContent = `Arrêter (${clock(s)})`; } });
        } catch {
            toast('Micro refusé ou indisponible.', 'error');

            return;
        }

        button.textContent = 'Arrêter';

        const blob = await answer.finished;

        answer = null;
        button.textContent = 'Répondre à voix';

        if (blob && blob.size >= 2000) {
            button.disabled = true;
            await complete({ audio: blob });
            button.disabled = false;
        }
    }

    // ---- Abandon, changement de mode
    function abandonVoice() {
        if (session) session.cancel();
        if (answer) answer.cancel();

        session = null;
        answer = null;
        clearTimers();

        if (voice.id) api.post(`/voix/${voice.id}/abandonner`).catch(() => {});

        voice = { id: null, text: '', prev: null, payload: null, resp: null, uncertain: [] };
        refs.questions = null;
    }

    function restartDictation() {
        abandonVoice();
        form.mark([]);
        form.set(blank(''));
        formBox.hidden = true;
        abandonBtn.hidden = true;
        drawIdle();
    }

    abandonBtn.addEventListener('click', restartDictation);

    function setMode(next) {
        mode = next;
        btnVoice.classList.toggle('on', mode === 'voice');
        btnKeyboard.classList.toggle('on', mode === 'keyboard');
        stage.hidden = mode !== 'voice';

        if (mode === 'keyboard') {
            abandonVoice();
            form.mark([]);
            form.set(blank(today));
            formBox.hidden = false;
            abandonBtn.hidden = true;
        } else {
            formBox.hidden = !voice.id;
            abandonBtn.hidden = !voice.id;

            if (!voice.id) {
                form.set(blank(''));
                drawIdle();
            }
        }
    }

    btnVoice.addEventListener('click', () => mode !== 'voice' && setMode('voice'));
    btnKeyboard.addEventListener('click', () => mode !== 'keyboard' && setMode('keyboard'));

    setMode(canRecord() ? 'voice' : 'keyboard');

    return {
        destroy() {
            clearTimeout(previewTimer);
            abandonVoice();
        },
    };
}