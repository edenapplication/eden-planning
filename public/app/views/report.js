import { api } from 'api';
import { h, toast, askForm, confirmDialog, dt } from 'ui';

const SHOW = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', day: 'numeric', month: 'long', year: 'numeric' });
const fmt = key => SHOW.format(new Date(`${key}T00:00:00Z`));

function tableEl(t) {
    const textCols = t.text_cols ?? 1;
    const cls = i => (i < textCols ? 'l' : '');

    return h('div', { class: 'rt-wrap' }, h('table', { class: 'rt' },
        h('thead', {}, h('tr', {}, t.columns.map((c, i) => h('th', { class: cls(i) }, c)))),
        h('tbody', {}, t.rows.map(r => h('tr', {}, r.map((cell, i) => h('td', { class: cls(i) }, cell)))))));
}

export async function render(root, params, ctx) {
    const id = Number(params[0]);
    const base = `/api/rapports/${id}`;
    const edits = new Map(); // textes modifiés et pas encore enregistrés
    let report = null;
    let saveBtn = null;

    ctx.setTitle('Rapport', '#/rapports');

    async function load() {
        const res = await api.get(base);

        report = res.data;
        ctx.cached(res.cached);
        draw();
    }

    const syncSave = () => { if (saveBtn) saveBtn.disabled = edits.size === 0; };

    async function save() {
        saveBtn.disabled = true;

        try {
            const res = await api.patch(base, { sections: Object.fromEntries(edits) });

            report = res.data;
            edits.clear();
            draw();
            toast('Modifications enregistrées.', 'success');
        } catch (e) {
            toast(e.message, 'error');
            syncSave();
        }
    }

    async function setStatus(status) {
        if (edits.size) {
            toast('Enregistrez d\'abord vos modifications.', 'error');

            return;
        }

        try {
            report = (await api.patch(base, { status })).data;
            draw();
            toast(status === 'final' ? 'Rapport finalisé.' : 'Rapport rouvert.', 'success');
        } catch (e) { toast(e.message, 'error'); }
    }

    async function rename() {
        const f = await askForm({
            title: 'Renommer le rapport',
            fields: [{ name: 'title', label: 'Titre', required: true, maxlength: 200, value: report.title }],
            submit: 'Enregistrer',
        });

        if (!f) return;

        try {
            report = (await api.patch(base, { title: f.title })).data;
            draw();
        } catch (e) { toast(e.message, 'error'); }
    }

    async function remove() {
        const ok = await confirmDialog({ title: 'Supprimer le rapport', message: 'Cette action est définitive.', confirm: 'Supprimer', danger: true });

        if (!ok) return;

        try {
            await api.del(base);
            location.hash = '#/rapports';
        } catch (e) { toast(e.message, 'error'); }
    }

    async function regenerate(section) {
        if (edits.has(section.key)) {
            const ok = await confirmDialog({
                title: 'Remplacer le texte ?',
                message: 'Vos modifications non enregistrées de cette section seront perdues.',
                confirm: 'Régénérer',
                danger: true,
            });

            if (!ok) return;
        }

        const f = await askForm({
            title: `Régénérer « ${section.title} »`,
            intro: 'Vous pouvez demander une précision : ton, longueur, point à développer.',
            fields: [{ name: 'note', label: 'Précision (facultatif)', type: 'textarea', maxlength: 300 }],
            submit: 'Régénérer',
        });

        if (!f) return;

        toast('Rédaction en cours…');

        try {
            const res = await api.post(`${base}/sections/${section.key}/regenerer`, { note: f.note });

            edits.delete(section.key);
            report = res.data;
            draw();
            toast('Passage régénéré.', 'success');
        } catch (e) { toast(e.message, 'error'); }
    }

    function sectionEl(s, final) {
        const parts = [h('h2', {}, s.title)];

        if (s.table) parts.push(tableEl(s.table));

        if (s.mode !== 'data') {
            const current = edits.has(s.key) ? edits.get(s.key) : (s.text || '');
            const area = h('textarea', {
                class: 'report-text',
                rows: Math.min(18, Math.max(4, Math.ceil(current.length / 55))),
                readonly: final,
                maxlength: 8000,
                placeholder: s.mode === 'manual' ? 'Rédigez cette section…' : 'Texte à rédiger : utilisez « Régénérer ce passage ».',
            });

            area.value = current;
            area.addEventListener('input', () => {
                if (area.value !== (s.text || '')) edits.set(s.key, area.value);
                else edits.delete(s.key);

                syncSave();
            });
            parts.push(area);

            if (s.flags && s.flags.length) {
                parts.push(h('div', { class: 'alert small' }, `Chiffres à vérifier dans ce texte : ${s.flags.join(', ')}. Ils ne figurent pas tels quels dans les données du rapport.`));
            }

            if (!final && (s.mode === 'ai' || s.mode === 'both')) {
                parts.push(h('div', { class: 'actions', style: 'justify-content:flex-start' },
                    h('button', { class: 'btn small', type: 'button', onclick: () => regenerate(s) }, 'Régénérer ce passage')));
            }
        }

        return h('section', { class: 'card report-section' }, ...parts);
    }

    function draw() {
        const meta = report.content.meta || {};
        const final = report.status === 'final';
        const scope = meta.scope || {};
        const guard = e => {
            if (edits.size) {
                e.preventDefault();
                toast('Enregistrez d\'abord vos modifications.', 'error');
            }
        };

        saveBtn = h('button', { class: 'btn primary', type: 'button', disabled: edits.size === 0, onclick: save }, 'Enregistrer');

        ctx.setTitle('Rapport', '#/rapports');

        root.replaceChildren(
            h('section', { class: 'card' },
                h('div', { class: 'row between' },
                    h('span', { class: 'tag' }, final ? 'Final' : 'Brouillon'),
                    meta.options && meta.options.anonymize ? h('span', { class: 'tag' }, 'Noms protégés') : null),
                h('h2', {}, report.title),
                h('p', { class: 'muted' }, `Du ${fmt(report.period_from)} au ${fmt(report.period_to)}`),
                h('p', { class: 'muted small' }, [
                    `${scope.users_count || 0} collaborateur(s)`,
                    scope.category ? `Catégorie : ${scope.category}` : null,
                    scope.exclude_personal ? 'Sans tâches personnelles' : null,
                ].filter(Boolean).join(' · ')),
                h('p', { class: 'muted small' }, `Généré le ${dt(report.generated_at)}${meta.generated_by ? ` par ${meta.generated_by}` : ''}${report.ai_model ? ` · ${report.ai_model}` : ''}`),
                h('p', { class: 'muted small' }, 'Les chiffres sont figés à la date de génération.')),

            meta.ai_error ? h('div', { class: 'alert danger' }, `La rédaction automatique a échoué : ${meta.ai_error} Les tableaux sont prêts ; utilisez « Régénérer ce passage » sur chaque section.`) : null,

            h('div', { class: 'actions', style: 'justify-content:flex-start' },
                final ? null : saveBtn,
                h('a', { class: 'btn', href: `/exports/rapports/${id}.docx`, download: '', onclick: guard }, 'Word'),
                h('a', { class: 'btn', href: `/exports/rapports/${id}.pdf`, download: '', onclick: guard }, 'PDF'),
                h('button', { class: 'btn', type: 'button', onclick: () => setStatus(final ? 'draft' : 'final') }, final ? 'Rouvrir' : 'Marquer comme final'),
                h('button', { class: 'btn', type: 'button', onclick: rename }, 'Renommer'),
                h('button', { class: 'btn danger-o', type: 'button', onclick: remove }, 'Supprimer')),

            ...report.content.sections.map(s => sectionEl(s, final)),
        );
    }

    await load();

    // Pas d'actualisation automatique tant que des modifications ne sont pas enregistrées
    return { refresh: () => (edits.size ? null : load().catch(() => {})) };
}