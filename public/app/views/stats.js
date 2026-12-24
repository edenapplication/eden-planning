import { api } from 'api';
import { h, toast, askForm, empty, fmtMinutes, RATINGS, TZ } from 'ui';

const KEY = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const todayKey = () => KEY.format(new Date());
const iso = d => d.toISOString().slice(0, 10);

const monthRange = offset => {
    const [y, m] = todayKey().split('-').map(Number);

    return [iso(new Date(Date.UTC(y, m - 1 + offset, 1))), iso(new Date(Date.UTC(y, m + offset, 0)))];
};

const PRESETS = [
    ['month', 'Ce mois', () => monthRange(0)],
    ['last', 'Mois dernier', () => monthRange(-1)],
    ['d30', '30 jours', () => {
        const t = todayKey();
        const d = new Date(`${t}T00:00:00Z`);

        d.setUTCDate(d.getUTCDate() - 29);

        return [iso(d), t];
    }],
    ['year', 'Cette année', () => {
        const y = todayKey().slice(0, 4);

        return [`${y}-01-01`, `${y}-12-31`];
    }],
];

// Conservé quand on quitte puis revient sur la page
const state = { preset: 'month', from: null, to: null, category: '', exclude: false, userIds: [] };

const num = v => Number(v).toLocaleString('fr-FR', { maximumFractionDigits: 1 });
const pct = v => (v === null || v === undefined ? '—' : `${num(v)} %`);
const mins = v => (v ? fmtMinutes(v) : '—');
const bar = v => h('div', { class: 'bar' }, h('i', { style: `width:${Math.max(0, Math.min(100, Number(v) || 0))}%` }));

function applyPreset(id) {
    const preset = PRESETS.find(p => p[0] === id);
    const [from, to] = preset[2]();

    state.preset = id;
    state.from = from;
    state.to = to;
}

export async function render(root, params, ctx) {
    ctx.setTitle('Statistiques', '#/');

    if (!state.from) applyPreset('month');

    const categories = (await api.get('/api/categories').catch(() => ({ data: [] }))).data;
    let scopeUsers = [];
    let token = 0;

    // ---- Filtres
    const chips = h('div', { class: 'chips' });
    const fromInput = h('input', { type: 'date' });
    const toInput = h('input', { type: 'date' });
    const apply = h('button', { class: 'btn small', type: 'button' }, 'Appliquer');
    const category = h('select', {}, h('option', { value: '' }, 'Toutes les catégories'), categories.map(c => h('option', { value: String(c.id) }, c.name)));
    const exclude = h('input', { type: 'checkbox' });
    const people = h('button', { class: 'btn small', type: 'button', hidden: true }, 'Tous les collaborateurs');
    const body = h('div', {});

    fromInput.value = state.from;
    toInput.value = state.to;
    category.value = state.category;
    exclude.checked = state.exclude;

    const drawChips = () => chips.replaceChildren(...PRESETS.map(([id, label]) => h('button', {
        type: 'button',
        class: `chip${state.preset === id ? ' on' : ''}`,
        onclick: () => { applyPreset(id); fromInput.value = state.from; toInput.value = state.to; drawChips(); load(); },
    }, label)));

    apply.addEventListener('click', () => {
        if (!fromInput.value || !toInput.value) {
            toast('Indiquez les deux dates.', 'error');

            return;
        }

        state.preset = 'custom';
        state.from = fromInput.value;
        state.to = toInput.value;
        drawChips();
        load();
    });

    category.addEventListener('change', () => { state.category = category.value; load(); });
    exclude.addEventListener('change', () => { state.exclude = exclude.checked; load(); });

    people.addEventListener('click', async () => {
        const f = await askForm({
            title: 'Collaborateurs',
            intro: 'Ne rien cocher revient à les afficher tous.',
            fields: [{ name: 'ids', type: 'checkboxes', options: scopeUsers.map(u => ({ value: u.id, label: u.name })), value: state.userIds.map(String) }],
            submit: 'Afficher',
        });

        if (!f) return;

        state.userIds = f.ids.map(Number);
        load();
    });

    const exportLink = ext => {
        const q = new URLSearchParams({ from: state.from, to: state.to });

        if (state.category) q.set('category_id', state.category);
        if (state.exclude) q.set('exclude_personal', '1');

        state.userIds.forEach(id => q.append('user_ids[]', id));

        return `/exports/statistiques.${ext}?${q}`;
    };

    // ---- Résultats
    function userCard(r) {
        const s = r.stats;

        return h('div', { class: 'card' },
            h('div', { class: 'row between' }, h('strong', {}, r.user.name), h('span', { class: 'tag' }, `${s.completed}/${s.base} terminées`)),
            r.user.job_title ? h('div', { class: 'muted small' }, r.user.job_title) : null,
            s.base ? bar(s.completion_rate) : h('div', { class: 'muted small' }, 'Aucune tâche échue sur la période.'),
            h('div', { class: 'muted small' }, `Réalisation ${pct(s.completion_rate)} · Délais ${pct(s.on_time_rate)} · En retard ${s.overdue_open} · Refusées/expirées ${s.rejected + s.expired}`),
            h('div', { class: 'muted small' }, `Temps réel ${mins(s.actual_minutes)} · Note ${s.avg_rating !== null ? `${num(s.avg_rating)}/5` : '—'}${s.not_evaluated ? ` · ${s.not_evaluated} non évaluée(s)` : ''}`));
    }

    function categoryCard(r) {
        const s = r.stats;

        return h('div', { class: 'card' },
            h('div', { class: 'row between' }, h('strong', {}, r.name), h('span', { class: 'tag' }, `${s.completed}/${s.base} terminées`)),
            s.base ? bar(s.completion_rate) : null,
            h('div', { class: 'muted small' }, `Réalisation ${pct(s.completion_rate)} · Délais ${pct(s.on_time_rate)} · Temps réel ${mins(s.actual_minutes)} · Note ${s.avg_rating !== null ? `${num(s.avg_rating)}/5` : '—'}`));
    }

    function draw(d) {
        const t = d.totals;

        if (!t.total) {
            body.replaceChildren(empty('Aucune tâche dont l\'échéance tombe dans cette période.'));

            return;
        }

        const tile = (value, label) => h('div', { class: 'tile' }, h('b', {}, value), h('span', {}, label));

        const rows = [
            ['Tâches comptées', t.base],
            ['Terminées', `${t.completed} (dans les délais : ${t.on_time})`],
            ['En retard (non terminées)', t.overdue_open],
            ['Refusées / expirées', `${t.rejected} / ${t.expired}`],
            ['À venir (pas encore échues)', t.upcoming],
            ['Annulées (exclues du calcul)', t.cancelled],
            ['Respect de l\'échéance initiale', pct(t.on_time_original_rate)],
            ['Temps réel passé', mins(t.actual_minutes)],
            ['Durée moyenne par tâche', mins(t.avg_minutes)],
            ['Temps estimé', mins(t.estimated_minutes)],
            ['Évaluées / non évaluées', `${t.evaluated} / ${t.not_evaluated}`],
        ];

        const dist = t.evaluated
            ? h('section', { class: 'card' },
                h('strong', {}, 'Évaluations'),
                RATINGS.map(([value, label]) => h('div', { class: 'dist' },
                    h('span', {}, label), bar((t.ratings[value] / t.evaluated) * 100), h('b', {}, t.ratings[value]))))
            : null;

        body.replaceChildren(
            h('div', { class: 'tiles' },
                tile(t.completed, 'Terminées'),
                tile(pct(t.completion_rate), 'Réalisation'),
                tile(pct(t.on_time_rate), 'Dans les délais'),
                tile(t.avg_rating !== null ? `${num(t.avg_rating)}/5` : '—', 'Note moyenne')),
            h('section', { class: 'card' }, h('dl', { class: 'kv' }, rows.map(([k, v]) => [h('dt', {}, k), h('dd', {}, String(v))]))),
            dist,
            d.by_user.length ? [h('h3', {}, 'Par collaborateur'), d.by_user.map(userCard)] : null,
            d.by_category.length ? [h('h3', {}, 'Par catégorie'), d.by_category.map(categoryCard)] : null,
            h('div', { class: 'export-row' },
                h('a', { class: 'btn', href: exportLink('xlsx'), download: '' }, 'Exporter en Excel'),
                h('a', { class: 'btn', href: exportLink('pdf'), download: '' }, 'Exporter en PDF')),
            h('details', { class: 'card' },
                h('summary', {}, 'Comment sont calculés ces chiffres ?'),
                h('p', { class: 'small' }, 'On compte les tâches dont l\'échéance tombe dans la période, hors annulées et hors tâches encore ouvertes et pas encore échues (« à venir »).'),
                h('p', { class: 'small' }, 'Réalisation : terminées ÷ tâches comptées. Délais : terminées avant l\'échéance actuelle ÷ terminées.'),
                h('p', { class: 'small' }, 'Temps réel : de la première mise en route à la fin, pauses et suspensions déduites.'),
                h('p', { class: 'small' }, 'Note : de 1 (Insuffisant) à 5 (Excellent). Une tâche non évaluée n\'est jamais comptée comme négative.')),
        );
    }

    async function load() {
        const mine = ++token;

        body.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));

        try {
            const res = await api.get('/api/statistiques', {
                from: state.from,
                to: state.to,
                category_id: state.category || null,
                exclude_personal: state.exclude ? 1 : null,
                user_ids: state.userIds,
            });

            if (mine !== token) return;

            ctx.cached(res.cached);
            scopeUsers = res.data.scope_users;
            people.hidden = scopeUsers.length <= 1;
            people.textContent = state.userIds.length ? `${state.userIds.length} collaborateur(s)` : 'Tous les collaborateurs';
            draw(res.data);
        } catch (e) {
            if (mine !== token) return;

            body.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    drawChips();

    root.replaceChildren(
        h('section', { class: 'card filters form' },
            chips,
            h('div', { class: 'grid2' },
                h('div', { class: 'field' }, h('label', {}, 'Du'), fromInput),
                h('div', { class: 'field' }, h('label', {}, 'Au (inclus)'), toInput)),
            h('div', { class: 'actions', style: 'justify-content:flex-start' }, apply),
            h('div', { class: 'field' }, h('label', {}, 'Catégorie'), category),
            h('label', { class: 'check' }, exclude, 'Sans les tâches personnelles'),
            h('div', { style: 'height:10px' }),
            people),
        body,
    );

    await load();

    return { refresh: () => load() };
}