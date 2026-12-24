import { api } from 'api';
import { h, toast, askForm, badge, TZ } from 'ui';
import { eventWhen } from 'view/events';

const KEY = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const TIME = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
const DAY = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' });
const SHORT = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', day: 'numeric', month: 'short' });

const keyOf = iso => KEY.format(new Date(iso));
const at = key => new Date(`${key}T00:00:00Z`);
const addDays = (key, n) => { const d = at(key); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const mondayOf = key => addDays(key, -((at(key).getUTCDay() + 6) % 7));
const cap = s => s.charAt(0).toUpperCase() + s.slice(1);
const safeColor = c => (/^#[0-9a-fA-F]{6}$/.test(c || '') ? c : '#64748B');
const minusMinute = iso => new Date(new Date(iso).getTime() - 60000).toISOString();

// Conservé quand on quitte puis revient sur l'agenda
const state = { mode: 'week', anchor: null, userIds: null };

export async function render(root, params, ctx) {
    ctx.setTitle('Agenda');

    const me = ctx.user;
    const today = keyOf(new Date().toISOString());

    if (!state.anchor) state.anchor = today;
    if (!state.userIds || !state.userIds.length) state.userIds = [me.id];

    const controls = h('div', {});
    const body = h('div', {});
    let token = 0;

    root.replaceChildren(controls, body);

    const range = () => {
        if (state.mode === 'day') return [state.anchor, state.anchor];

        const monday = mondayOf(state.anchor);

        return [monday, addDays(monday, 6)];
    };

    function step(direction) {
        state.anchor = addDays(state.anchor, direction * (state.mode === 'day' ? 1 : 7));
        drawControls();
        load();
    }

    async function pickPeople() {
        let users;

        try {
            users = (await api.get('/api/utilisateurs', { usage: 'view' })).data;
        } catch (e) {
            toast(e.message, 'error');

            return;
        }

        const f = await askForm({
            title: 'Agenda de…',
            intro: 'Vous voyez vous-même et les collaborateurs de niveau inférieur.',
            fields: [{ name: 'ids', type: 'checkboxes', options: users.map(u => ({ value: u.id, label: u.id === me.id ? `Moi (${u.name})` : u.name })), value: state.userIds.map(String) }],
            submit: 'Afficher',
        });

        if (!f || !f.ids.length) return;

        state.userIds = f.ids.map(Number).slice(0, 20);
        drawControls();
        load();
    }

    function drawControls() {
        const [from, to] = range();
        const label = state.mode === 'day' ? cap(DAY.format(at(from))) : `${SHORT.format(at(from))} – ${SHORT.format(at(to))}`;
        const modeBtn = (value, text) => h('button', {
            type: 'button',
            class: state.mode === value ? 'on' : '',
            onclick: () => { state.mode = value; drawControls(); load(); },
        }, text);

        controls.replaceChildren(
            h('div', { class: 'seg' }, modeBtn('day', 'Jour'), modeBtn('week', 'Semaine')),
            h('div', { class: 'agenda-nav' },
                h('button', { class: 'btn small', type: 'button', 'aria-label': 'Précédent', onclick: () => step(-1) }, '‹'),
                h('div', { class: 'range' }, label),
                h('button', { class: 'btn small', type: 'button', 'aria-label': 'Suivant', onclick: () => step(1) }, '›')),
            h('div', { class: 'row' },
                h('button', { class: 'btn small', type: 'button', onclick: () => { state.anchor = today; drawControls(); load(); } }, 'Aujourd\'hui'),
                h('button', { class: 'btn small', type: 'button', onclick: pickPeople },
                    state.userIds.length === 1 && state.userIds[0] === me.id ? 'Mon agenda' : `${state.userIds.length} personne(s)`),
                h('a', { class: 'btn small', href: '#/evenements' }, 'Événements')),
        );
    }

    function item(t, multi) {
        const fixed = t.planning_mode === 'fixed_slot';
        const time = fixed
            ? `${TIME.format(new Date(t.planned_start_at))} – ${TIME.format(new Date(t.planned_end_at))}`
            : `Échéance ${TIME.format(new Date(t.due_at))}`;
        const who = multi && t.assignee ? ` · ${t.assignee.name}` : '';
        const props = {
            class: `card agenda-item${t.masked ? ' masked' : ''}`,
            style: `border-left: 4px solid ${safeColor(t.assignee && t.assignee.color)}`,
        };
        const content = [
            h('div', { class: 'row between' }, h('span', { class: 'title' }, t.masked ? 'Occupé' : t.title), t.masked ? null : badge(t.status)),
            h('div', { class: 'muted small' }, time + who),
        ];

        // Une tâche confidentielle d'autrui reste un simple créneau, sans lien
        return t.masked ? h('div', props, ...content) : h('a', { ...props, href: `#/tache/${t.id}` }, ...content);
    }

    function eventItem(e, multi, names) {
        const who = multi ? (e.user_ids || []).map(id => names[id]).filter(Boolean).join(', ') : '';
        const props = { class: `card agenda-item event${e.masked ? ' masked' : ''}`, style: 'border-left: 4px solid #6941c6' };
        const content = [
            h('div', { class: 'row between' }, h('span', { class: 'title' }, e.masked ? 'Occupé' : e.title), h('span', { class: 'tag event' }, 'Événement')),
            h('div', { class: 'muted small' }, eventWhen(e) + (who ? ` · ${who}` : '')),
        ];

        // Un événement confidentiel d'autrui reste un simple créneau, sans lien
        return e.masked ? h('div', props, ...content) : h('a', { ...props, href: `#/evenement/${e.id}` }, ...content);
    }

    function draw(data, from) {
        const multi = data.users.length > 1;
        const names = Object.fromEntries(data.users.map(u => [u.id, u.name]));
        const days = state.mode === 'day' ? 1 : 7;
        const holidays = Object.fromEntries(data.holidays.map(x => [x.date, x.name]));
        const events = data.events || [];

        const absences = data.absences.map(a => ({
            user: names[a.user_id] || '',
            label: a.type.label,
            startKey: keyOf(a.starts_at),
            endKey: keyOf(minusMinute(a.ends_at)),
        }));

        const when = t => (t.planning_mode === 'fixed_slot' ? t.planned_start_at : t.due_at);

        const groups = Array.from({ length: days }, (_, i) => {
            const key = addDays(from, i);
            const away = absences.filter(a => a.startKey <= key && key <= a.endKey);

            const entries = [
                ...data.tasks.filter(t => keyOf(when(t)) === key).map(t => ({ at: new Date(when(t)).getTime(), node: item(t, multi) })),
                ...events
                    .filter(e => keyOf(e.starts_at) <= key && key <= keyOf(minusMinute(e.ends_at)))
                    .map(e => ({ at: keyOf(e.starts_at) === key ? new Date(e.starts_at).getTime() : 0, node: eventItem(e, multi, names) })),
            ].sort((x, y) => x.at - y.at);

            return h('section', { class: 'agenda-day' },
                h('h3', {},
                    cap(DAY.format(at(key))),
                    key === today ? h('span', { class: 'tag' }, 'Aujourd\'hui') : null,
                    holidays[key] ? h('span', { class: 'tag pr-high' }, `Férié : ${holidays[key]}`) : null),
                away.map(a => h('div', { class: 'agenda-note' }, `${multi ? `${a.user} : ` : ''}${a.label}`)),
                entries.length ? entries.map(x => x.node) : h('div', { class: 'muted small', style: 'margin:0 0 10px' }, state.mode === 'day' ? 'Rien de prévu.' : '—'));
        });

        body.replaceChildren(...groups);
    }

    async function load() {
        const mine = ++token;
        const [from, to] = range();

        body.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));

        try {
            const res = await api.get('/api/agenda', { from, to, user_ids: state.userIds });

            if (mine !== token) return;

            ctx.cached(res.cached);
            draw(res.data, from);
        } catch (e) {
            if (mine !== token) return;

            body.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    drawControls();
    await load();

    return { refresh: () => load() };
}