import { api } from 'api';
import { h, toast, askForm, empty, TZ } from 'ui';

const KEY = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const SHOW = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' });
const todayKey = () => KEY.format(new Date());
const iso = d => d.toISOString().slice(0, 10);
const fmt = key => SHOW.format(new Date(`${key}T00:00:00Z`));

const monthRange = offset => {
    const [y, m] = todayKey().split('-').map(Number);

    return [iso(new Date(Date.UTC(y, m - 1 + offset, 1))), iso(new Date(Date.UTC(y, m + offset, 0)))];
};

const quarterRange = offset => {
    const [y, m] = todayKey().split('-').map(Number);
    const q = Math.floor((m - 1) / 3) + offset;

    return [iso(new Date(Date.UTC(y, q * 3, 1))), iso(new Date(Date.UTC(y, q * 3 + 3, 0)))];
};

const PRESETS = [
    ['last', 'Mois dernier', () => monthRange(-1)],
    ['month', 'Ce mois', () => monthRange(0)],
    ['lastq', 'Trimestre dernier', () => quarterRange(-1)],
    ['quarter', 'Ce trimestre', () => quarterRange(0)],
    ['year', 'Cette année', () => { const y = todayKey().slice(0, 4); return [`${y}-01-01`, `${y}-12-31`]; }],
];

// Conservé quand on quitte puis revient sur la page
const state = { preset: 'last', from: null, to: null, template: '', title: '', category: '', exclude: false, titles: true, anonymize: true, userIds: [] };

function applyPreset(id) {
    const [from, to] = PRESETS.find(p => p[0] === id)[2]();

    state.preset = id;
    state.from = from;
    state.to = to;
}

/** Aplatit les listes et retire les valeurs vides avant de les confier au DOM. */
const clean = nodes => nodes.flat(Infinity).filter(n => n !== null && n !== undefined && n !== false);

export async function render(root, params, ctx) {
    ctx.setTitle('Rapports', '#/');

    if (!state.from) applyPreset('last');

    const [optRes, catRes, schedRes] = await Promise.all([
        api.get('/api/rapports/options'),
        api.get('/api/categories').catch(() => ({ data: [] })),
        api.get('/api/rapports/planification').catch(() => null),
    ]);

    const opts = optRes.data ?? optRes;
    ctx.cached(optRes.cached);

    if (!state.template || !opts.templates.some(t => String(t.id) === state.template)) {
        const def = opts.templates.find(t => t.is_default) || opts.templates[0];

        state.template = def ? String(def.id) : '';
    }

    // ---- Formulaire de génération
    const chips = h('div', { class: 'chips' });
    const fromInput = h('input', { type: 'date' });
    const toInput = h('input', { type: 'date' });
    const titleInput = h('input', { type: 'text', maxlength: 200, placeholder: 'Titre (facultatif)' });
    const template = h('select', {}, opts.templates.map(t => h('option', { value: String(t.id) }, t.name)));
    const category = h('select', {}, h('option', { value: '' }, 'Toutes les catégories'), catRes.data.map(c => h('option', { value: String(c.id) }, c.name)));
    const people = h('button', { class: 'btn small', type: 'button', hidden: opts.scope_users.length <= 1 }, 'Tous les collaborateurs');
    const exclude = h('input', { type: 'checkbox' });
    const titles = h('input', { type: 'checkbox' });
    const anonymize = h('input', { type: 'checkbox' });
    const generate = h('button', { class: 'btn primary big', type: 'button' }, 'Générer le rapport');
    const stage = h('div', {});
    const list = h('div', {});

    fromInput.value = state.from;
    toInput.value = state.to;
    titleInput.value = state.title;
    template.value = state.template;
    category.value = state.category;
    exclude.checked = state.exclude;
    titles.checked = state.titles;
    anonymize.checked = state.anonymize;

    const drawChips = () => chips.replaceChildren(...PRESETS.map(([id, label]) => h('button', {
        type: 'button',
        class: `chip${state.preset === id ? ' on' : ''}`,
        onclick: () => { applyPreset(id); fromInput.value = state.from; toInput.value = state.to; drawChips(); },
    }, label)));

    const syncPeople = () => { people.textContent = state.userIds.length ? `${state.userIds.length} collaborateur(s)` : 'Tous les collaborateurs'; };

    fromInput.addEventListener('change', () => { state.preset = 'custom'; state.from = fromInput.value; drawChips(); });
    toInput.addEventListener('change', () => { state.preset = 'custom'; state.to = toInput.value; drawChips(); });
    titleInput.addEventListener('input', () => { state.title = titleInput.value; });
    template.addEventListener('change', () => { state.template = template.value; });
    category.addEventListener('change', () => { state.category = category.value; });
    exclude.addEventListener('change', () => { state.exclude = exclude.checked; });
    titles.addEventListener('change', () => { state.titles = titles.checked; });
    anonymize.addEventListener('change', () => { state.anonymize = anonymize.checked; });

    people.addEventListener('click', async () => {
        const f = await askForm({
            title: 'Collaborateurs',
            intro: 'Ne rien cocher revient à les inclure tous.',
            fields: [{ name: 'ids', type: 'checkboxes', options: opts.scope_users.map(u => ({ value: u.id, label: u.name })), value: state.userIds.map(String) }],
            submit: 'Valider',
        });

        if (!f) return;

        state.userIds = f.ids.map(Number);
        syncPeople();
    });

    async function run() {
        if (!state.from || !state.to) {
            toast('Indiquez les deux dates.', 'error');

            return;
        }

        const label = h('p', { class: 'muted small' }, 'Rédaction en cours…');
        let seconds = 0;
        const timer = setInterval(() => {
            seconds += 1;
            label.textContent = `Rédaction en cours… ${seconds} s (comptez 10 à 40 secondes)`;
        }, 1000);

        generate.disabled = true;
        stage.replaceChildren(h('div', { class: 'card gen-box' }, h('div', { class: 'spinner' }), label));

        try {
            const res = await api.post('/api/rapports', {
                template_id: state.template ? Number(state.template) : null,
                title: state.title.trim() || null,
                from: state.from,
                to: state.to,
                user_ids: state.userIds,
                category_id: state.category ? Number(state.category) : null,
                exclude_personal: state.exclude,
                include_titles: state.titles,
                anonymize: state.anonymize,
            });

            toast('Rapport généré.', 'success');
            location.hash = `#/rapport/${res.data.id}`;
        } catch (e) {
            stage.replaceChildren();
            toast(e.message || 'Génération impossible.', 'error');
        } finally {
            clearInterval(timer);
            generate.disabled = false;
        }
    }

    generate.addEventListener('click', run);

    const option = (input, text, help) => [h('label', { class: 'check' }, input, text), help ? h('div', { class: 'muted small opt-help' }, help) : null];

    // ---- Rapport mensuel automatique
    function scheduleCard(initial) {
        let s = initial;
        const box = h('section', { class: 'card form' });

        function draw() {
            const enabled = h('input', { type: 'checkbox', checked: s.enabled });
            const day = h('select', {}, Array.from({ length: 28 }, (_, i) => h('option', { value: String(i + 1) }, String(i + 1))));
            const tpl = h('select', {}, opts.templates.map(t => h('option', { value: String(t.id) }, t.name)));
            const sTitles = h('input', { type: 'checkbox', checked: s.options.include_titles });
            const sAnon = h('input', { type: 'checkbox', checked: s.options.anonymize });
            const sExclude = h('input', { type: 'checkbox', checked: s.options.exclude_personal });
            const save = h('button', { class: 'btn primary', type: 'button' }, 'Enregistrer');
            const defaultId = (opts.templates.find(t => t.is_default) || opts.templates[0] || {}).id;

            day.value = String(s.day_of_month);
            tpl.value = String(s.template_id || defaultId || '');

            save.addEventListener('click', async () => {
                save.disabled = true;

                try {
                    s = (await api.put('/api/rapports/planification', {
                        enabled: enabled.checked,
                        day_of_month: Number(day.value),
                        template_id: tpl.value ? Number(tpl.value) : null,
                        options: { include_titles: sTitles.checked, anonymize: sAnon.checked, exclude_personal: sExclude.checked },
                    })).data;

                    toast('Réglage enregistré.', 'success');
                    draw();
                } catch (e) {
                    toast(e.message, 'error');
                    save.disabled = false;
                }
            });

            const lines = [];

            if (s.last_period_label) lines.push(`Dernier rapport automatique : ${s.last_period_label}.`);
            if (s.enabled && s.due_now) lines.push('Génération imminente (au prochain passage du planificateur).');
            else if (s.enabled && s.next_run_date) lines.push(`Prochain rapport : le ${fmt(s.next_run_date)}, pour ${s.next_period_label}.`);

            box.replaceChildren(...clean([
                h('strong', {}, 'Rapport mensuel automatique'),
                h('p', { class: 'muted small' }, 'Chaque mois, à 7 h (heure de Douala), le rapport du mois précédent est généré et vous recevez une alerte. Relisez-le avant de le diffuser.'),
                h('label', { class: 'check' }, enabled, 'Activer'),
                h('div', { class: 'field', style: 'margin-top:8px' }, h('label', {}, 'Jour du mois (1 à 28)'), day),
                opts.templates.length > 1 ? h('div', { class: 'field' }, h('label', {}, 'Modèle'), tpl) : null,
                option(sTitles, 'Inclure les titres des tâches'),
                option(sAnon, 'Protéger les noms des collaborateurs'),
                option(sExclude, 'Sans les tâches personnelles'),
                lines.map(l => h('div', { class: 'muted small' }, l)),
                s.last_report_id ? h('a', { class: 'btn small', href: `#/rapport/${s.last_report_id}`, style: 'margin-top:6px' }, 'Ouvrir le dernier rapport') : null,
                s.last_error ? h('div', { class: 'alert small', style: 'margin-top:8px' }, s.last_error) : null,
                h('div', { class: 'actions' }, save),
            ]));
        }

        draw();

        return box;
    }

    drawChips();
    syncPeople();

    root.replaceChildren(...clean([
        h('section', { class: 'card filters form' },
            h('strong', {}, 'Nouveau rapport'),
            h('div', { style: 'height:8px' }),
            opts.templates.length > 1 ? h('div', { class: 'field' }, h('label', {}, 'Modèle'), template) : null,
            h('div', { class: 'field' }, h('label', {}, 'Titre'), titleInput),
            chips,
            h('div', { class: 'grid2' },
                h('div', { class: 'field' }, h('label', {}, 'Du'), fromInput),
                h('div', { class: 'field' }, h('label', {}, 'Au (inclus)'), toInput)),
            h('div', { class: 'field' }, h('label', {}, 'Catégorie'), category),
            people,
            h('div', { style: 'height:10px' }),
            option(exclude, 'Sans les tâches personnelles'),
            option(titles, 'Inclure les titres des tâches', 'Pour les faits marquants, retards et perspectives. Jamais pour les tâches confidentielles. Les titres sont envoyés tels quels à l\'IA.'),
            option(anonymize, 'Protéger les noms des collaborateurs', 'Les noms sont remplacés par des codes avant l\'envoi à l\'IA, puis remis dans le texte.'),
            h('div', { class: 'muted small' }, `Rédactions IA aujourd'hui : ${opts.quota.used} sur ${opts.quota.limit}.`),
            !opts.ai_configured ? h('div', { class: 'alert danger small' }, 'Aucune clé IA configurée : les tableaux seront créés, mais pas les textes.') : null,
            generate),
        stage,
        schedRes ? scheduleCard(schedRes.data) : null,
        h('h3', {}, 'Mes rapports'),
        list,
    ]));

    async function loadList() {
        try {
            const res = await api.get('/api/rapports');

            list.replaceChildren(...(res.data.length ? res.data.map(r => h('a', { class: 'card', href: `#/rapport/${r.id}` },
                h('div', { class: 'row between' }, h('strong', {}, r.title), h('span', { class: 'tag' }, r.status === 'final' ? 'Final' : 'Brouillon')),
                h('div', { class: 'muted small' }, `Du ${fmt(r.period_from)} au ${fmt(r.period_to)}`))) : [empty('Aucun rapport pour le moment.')]));
        } catch (e) {
            list.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    await loadList();

    return { refresh: loadList };
}