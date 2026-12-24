import { api } from 'api';
import { h, toast, confirmDialog, empty } from 'ui';

const clone = v => JSON.parse(JSON.stringify(v));

const newSection = () => ({ key: null, title: '', source: 'none', mode: 'ai', instruction: '', enabled: true });

export async function render(root, params, ctx) {
    ctx.setTitle('Modèles de rapport', '#/admin');

    let templates = [];
    let meta = { sources: [], modes: [], table_sources: [] };
    let draft = null;

    const fail = e => toast(e.message || 'Une erreur est survenue.', 'error');

    async function load() {
        const res = await api.get('/api/admin/modeles-rapports');

        templates = res.data.templates;
        meta = { sources: res.data.sources, modes: res.data.modes, table_sources: res.data.table_sources };
        drawList();
    }

    // ------------------------------------------------------------ Liste

    function card(t) {
        const active = t.sections.filter(s => s.enabled);

        return h('div', { class: 'card' },
            h('div', { class: 'row between' }, h('strong', {}, t.name), t.is_default ? h('span', { class: 'tag' }, 'Par défaut') : null),
            t.description ? h('div', { class: 'muted small' }, t.description) : null,
            h('div', { class: 'small', style: 'margin-top:4px' }, `${active.length} section(s) : ${active.map(s => s.title).join(' · ')}`),
            h('div', { class: 'actions' },
                h('button', { class: 'btn small', type: 'button', onclick: () => { draft = clone(t); drawEditor(); } }, 'Modifier'),
                h('button', { class: 'btn small', type: 'button', onclick: () => { draft = { ...clone(t), id: null, name: `${t.name} (copie)` }; drawEditor(); } }, 'Dupliquer'),
                t.is_default ? null : h('button', { class: 'btn small', type: 'button', onclick: () => makeDefault(t) }, 'Par défaut'),
                t.is_default ? null : h('button', { class: 'btn small danger-o', type: 'button', onclick: () => remove(t) }, 'Supprimer')));
    }

    async function makeDefault(t) {
        try {
            await api.post(`/api/admin/modeles-rapports/${t.id}/defaut`);
            toast('Modèle par défaut changé.', 'success');
            await load();
        } catch (e) { fail(e); }
    }

    async function remove(t) {
        const ok = await confirmDialog({ title: 'Supprimer le modèle', message: `Supprimer « ${t.name} » ? Les rapports déjà générés sont conservés.`, confirm: 'Supprimer', danger: true });

        if (!ok) return;

        try {
            await api.del(`/api/admin/modeles-rapports/${t.id}`);
            await load();
        } catch (e) { fail(e); }
    }

    function drawList() {
        draft = null;
        ctx.setTitle('Modèles de rapport', '#/admin');

        root.replaceChildren(
            h('p', { class: 'muted small' }, 'Un modèle définit le plan d\'un rapport : ses sections, leur ordre et, pour chacune, ce que l\'IA doit rédiger. Les chiffres sont toujours calculés par l\'application, jamais par l\'IA.'),
            h('div', { class: 'row' }, h('button', {
                class: 'btn primary small',
                type: 'button',
                onclick: () => { draft = { id: null, name: '', description: '', sections: [{ ...newSection(), title: 'Résumé', source: 'overview' }] }; drawEditor(); },
            }, 'Nouveau modèle')),
            h('div', { style: 'height:10px' }),
            ...(templates.length ? templates.map(card) : [empty('Aucun modèle.')]),
        );
    }

    // ------------------------------------------------------------ Éditeur

    const sourceOptions = mode => {
        if (['data', 'both'].includes(mode)) return meta.sources.filter(s => meta.table_sources.includes(s.value));

        return meta.sources;
    };

    function sectionCard(s, i) {
        const total = draft.sections.length;
        const title = h('input', { type: 'text', maxlength: 150, placeholder: 'Titre de la section' });
        const enabled = h('input', { type: 'checkbox', checked: !!s.enabled });
        const mode = h('select', {}, meta.modes.map(m => h('option', { value: m.value }, m.label)));
        const instruction = h('textarea', { rows: 3, maxlength: 1000, placeholder: 'Ce que l\'IA doit rédiger : longueur, points à traiter, ton…' });

        title.value = s.title;
        mode.value = s.mode;
        instruction.value = s.instruction || '';

        title.addEventListener('input', () => { s.title = title.value; });
        enabled.addEventListener('change', () => { s.enabled = enabled.checked; });
        instruction.addEventListener('input', () => { s.instruction = instruction.value; });

        mode.addEventListener('change', () => {
            s.mode = mode.value;

            if (s.mode === 'manual') s.source = 'none';
            else if (['data', 'both'].includes(s.mode) && !meta.table_sources.includes(s.source)) s.source = meta.table_sources[0];

            drawEditor();
        });

        const nodes = [
            h('div', { class: 'field' }, h('label', {}, 'Titre'), title),
            h('div', { class: 'field' }, h('label', {}, 'Contenu'), mode),
        ];

        if (s.mode !== 'manual') {
            const source = h('select', {}, sourceOptions(s.mode).map(o => h('option', { value: o.value }, o.label)));

            source.value = s.source;
            source.addEventListener('change', () => { s.source = source.value; });
            nodes.push(h('div', { class: 'field' }, h('label', {}, 'Données utilisées'), source));
        }

        if (['ai', 'both'].includes(s.mode)) {
            nodes.push(h('div', { class: 'field' }, h('label', {}, 'Consigne pour l\'IA'), instruction));
        }

        return h('section', { class: `card form section-edit${s.enabled ? '' : ' off'}` },
            h('div', { class: 'row between' }, h('strong', {}, `Section ${i + 1}`), h('label', { class: 'check' }, enabled, 'Active')),
            ...nodes,
            h('div', { class: 'actions', style: 'justify-content:flex-start' },
                h('button', { class: 'btn small', type: 'button', disabled: i === 0, onclick: () => { [draft.sections[i - 1], draft.sections[i]] = [draft.sections[i], draft.sections[i - 1]]; drawEditor(); } }, '↑ Monter'),
                h('button', { class: 'btn small', type: 'button', disabled: i === total - 1, onclick: () => { [draft.sections[i + 1], draft.sections[i]] = [draft.sections[i], draft.sections[i + 1]]; drawEditor(); } }, '↓ Descendre'),
                h('button', { class: 'btn small danger-o', type: 'button', disabled: total === 1, onclick: () => { draft.sections.splice(i, 1); drawEditor(); } }, 'Retirer')));
    }

    function drawEditor() {
        ctx.setTitle(draft.id ? 'Modifier le modèle' : 'Nouveau modèle', '#/admin');

        const name = h('input', { type: 'text', maxlength: 150 });
        const description = h('textarea', { rows: 2, maxlength: 500 });
        const save = h('button', { class: 'btn primary big', type: 'button' }, 'Enregistrer le modèle');

        name.value = draft.name;
        description.value = draft.description || '';
        name.addEventListener('input', () => { draft.name = name.value; });
        description.addEventListener('input', () => { draft.description = description.value; });

        save.addEventListener('click', async () => {
            const body = {
                name: draft.name.trim(),
                description: (draft.description || '').trim() || null,
                sections: draft.sections.map(s => ({
                    key: s.key || null,
                    title: s.title.trim(),
                    source: s.mode === 'manual' ? 'none' : s.source,
                    mode: s.mode,
                    instruction: ['ai', 'both'].includes(s.mode) ? (s.instruction || '').trim() : '',
                    enabled: !!s.enabled,
                })),
            };

            if (body.name.length < 3) {
                toast('Donnez un nom au modèle (3 caractères minimum).', 'error');

                return;
            }

            if (body.sections.some(s => !s.title)) {
                toast('Chaque section doit avoir un titre.', 'error');

                return;
            }

            save.disabled = true;

            try {
                if (draft.id) await api.put(`/api/admin/modeles-rapports/${draft.id}`, body);
                else await api.post('/api/admin/modeles-rapports', body);

                toast('Modèle enregistré.', 'success');
                await load();
            } catch (e) {
                fail(e);
            } finally {
                save.disabled = false;
            }
        });

        root.replaceChildren(
            h('section', { class: 'card form' },
                h('div', { class: 'field' }, h('label', {}, 'Nom du modèle *'), name),
                h('div', { class: 'field' }, h('label', {}, 'Description'), description)),
            h('h3', {}, 'Sections (dans l\'ordre du rapport)'),
            ...draft.sections.map(sectionCard),
            h('button', { class: 'btn big', type: 'button', onclick: () => { draft.sections.push(newSection()); drawEditor(); } }, 'Ajouter une section'),
            save,
            h('button', { class: 'btn big', type: 'button', onclick: drawList }, 'Annuler'),
            h('details', { class: 'card' },
                h('summary', {}, 'Aide : les contenus possibles'),
                h('p', { class: 'small' }, 'Tableau seul : les chiffres de la source choisie, sans texte.'),
                h('p', { class: 'small' }, 'Texte rédigé par l\'IA : un commentaire écrit à partir de toutes les données. Les consignes sont libres (par exemple « 5 lignes, ton formel, insister sur les retards »).'),
                h('p', { class: 'small' }, 'Tableau + texte IA : les deux, le tableau en premier.'),
                h('p', { class: 'small' }, 'Texte écrit à la main : une zone vide que vous remplissez dans le rapport.')),
        );
    }

    await load();

    return { refresh: () => (draft ? null : load().catch(() => {})) };
}