import { api } from 'api';
import { h, toast, askForm, badge, TZ } from 'ui';
import { eventWhen } from 'view/events';

const KEY = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });
const TIME = new Intl.DateTimeFormat('fr-FR', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
const DAY = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', weekday: 'long', day: 'numeric', month: 'long' });
const SHORT = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', day: 'numeric', month: 'short' });
const PARTS = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });

const keyOf = iso => KEY.format(new Date(iso));
const at = key => new Date(`${key}T00:00:00Z`);
const addDays = (key, n) => { const d = at(key); d.setUTCDate(d.getUTCDate() + n); return d.toISOString().slice(0, 10); };
const mondayOf = key => addDays(key, -((at(key).getUTCDay() + 6) % 7));
const cap = s => s.charAt(0).toUpperCase() + s.slice(1);
const safeColor = c => (/^#[0-9a-fA-F]{6}$/.test(c || '') ? c : '#64748B');
const minusMinute = iso => new Date(new Date(iso).getTime() - 60000).toISOString();

/** Jour et minute (depuis minuit) d'un instant, en heure de Douala. */
function local(iso) {
    const p = Object.fromEntries(PARTS.formatToParts(new Date(iso)).map(x => [x.type, x.value]));

    return { key: `${p.year}-${p.month}-${p.day}`, min: Number(p.hour) * 60 + Number(p.minute) };
}

/** Minute d'un instant sur le jour « key » : 0 s'il est avant, 1440 s'il est après. */
function minuteOn(iso, key) {
    const l = local(iso);

    if (l.key === key) return l.min;

    return l.key < key ? 0 : 1440;
}

const hhmm = m => (m >= 1440 ? '24:00' : `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`);

/** Répartit les éléments qui se chevauchent côte à côte. */
function layout(segments) {
    segments.sort((a, b) => a.s - b.s || b.e - a.e);

    const out = [];
    let cluster = [];
    let lanes = [];
    let clusterEnd = 0;

    const flush = () => {
        cluster.forEach(c => { c.lanes = lanes.length; });
        out.push(...cluster);
        cluster = [];
        lanes = [];
        clusterEnd = 0;
    };

    for (const seg of segments) {
        if (cluster.length && seg.s >= clusterEnd) flush();

        let lane = lanes.findIndex(end => end <= seg.s);

        if (lane === -1) {
            lane = lanes.length;
            lanes.push(seg.e);
        } else {
            lanes[lane] = seg.e;
        }

        seg.lane = lane;
        cluster.push(seg);
        clusterEnd = Math.max(clusterEnd, seg.e);
    }

    if (cluster.length) flush();

    return out;
}

// Conservé quand on quitte puis revient sur l'agenda
const state = { mode: 'week', anchor: null, userIds: null, layout: 'grid' };

export async function render(root, params, ctx) {
    ctx.setTitle('Agenda');

    const me = ctx.user;
    const today = keyOf(new Date().toISOString());
    const wide = window.matchMedia('(min-width: 900px)');
    const PX = 0.8; // pixels par minute : 48 px par heure

    if (!state.anchor) state.anchor = today;
    if (!state.userIds || !state.userIds.length) state.userIds = [me.id];

    const controls = h('div', {});
    const body = h('div', {});
    let token = 0;
    let last = null;

    root.replaceChildren(controls, body);

    const useGrid = () => wide.matches && state.layout !== 'list';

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
        const layoutBtn = (value, text) => h('button', {
            type: 'button',
            class: (value === 'grid') === useGrid() ? 'on' : '',
            onclick: () => { state.layout = value; drawControls(); redraw(); },
        }, text);

        controls.replaceChildren(
            h('div', { class: 'seg' }, modeBtn('day', 'Jour'), modeBtn('week', 'Semaine')),
            wide.matches ? h('div', { class: 'seg' }, layoutBtn('grid', 'Grille horaire'), layoutBtn('list', 'Liste')) : null,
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

    // ------------------------------------------------------------ Vue en liste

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

    function context(data) {
        const names = Object.fromEntries(data.users.map(u => [u.id, u.name]));

        return {
            multi: data.users.length > 1,
            names,
            holidays: Object.fromEntries(data.holidays.map(x => [x.date, x.name])),
            events: data.events || [],
            absences: data.absences.map(a => ({
                user: names[a.user_id] || '',
                label: a.type.label,
                startKey: keyOf(a.starts_at),
                endKey: keyOf(minusMinute(a.ends_at)),
            })),
        };
    }

    function drawList(data, from) {
        const { multi, names, holidays, events, absences } = context(data);
        const days = state.mode === 'day' ? 1 : 7;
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

    // ------------------------------------------------------------ Grille horaire

    function block(sg, startMin, multi, names) {
        const it = sg.item;
        const masked = !!it.masked;
        const top = (sg.s - startMin) * PX;
        const height = Math.max(20, (sg.e - sg.s) * PX - 2);
        const left = (sg.lane / sg.lanes) * 100;
        const width = 100 / sg.lanes;
        const color = sg.kind === 'event' ? '#6941c6' : safeColor(it.assignee && it.assignee.color);
        const who = multi
            ? (sg.kind === 'event' ? (it.user_ids || []).map(id => names[id]).filter(Boolean).join(', ') : (it.assignee ? it.assignee.name : ''))
            : '';

        const props = {
            class: `ag-block ${sg.kind}${masked ? ' masked' : ''}`,
            style: `top:${top}px;height:${height}px;left:calc(${left}% + 1px);width:calc(${width}% - 2px);border-left-color:${color}`,
        };
        const inner = [
            h('strong', {}, masked ? 'Occupé' : it.title),
            h('div', { class: 'small' }, `${hhmm(sg.s)}–${hhmm(sg.e)}${who ? ` · ${who}` : ''}`),
        ];

        // Un élément confidentiel d'autrui reste un simple créneau, sans lien
        return masked ? h('div', props, ...inner) : h('a', { ...props, href: sg.kind === 'event' ? `#/evenement/${it.id}` : `#/tache/${it.id}` }, ...inner);
    }

    function drawGrid(data, from) {
        const { multi, names, holidays, events, absences } = context(data);
        const days = state.mode === 'day' ? 1 : 7;
        const keys = Array.from({ length: days }, (_, i) => addDays(from, i));
        const perDay = Object.fromEntries(keys.map(k => [k, { segs: [], dues: [] }]));

        data.tasks.forEach(t => {
            if (t.planning_mode === 'fixed_slot') {
                const first = keyOf(t.planned_start_at);
                const lastKey = keyOf(minusMinute(t.planned_end_at));

                keys.filter(k => first <= k && k <= lastKey).forEach(k => {
                    const s = minuteOn(t.planned_start_at, k);

                    perDay[k].segs.push({ kind: 'task', item: t, s, e: Math.max(minuteOn(t.planned_end_at, k), s + 20) });
                });
            } else if (t.due_at && perDay[keyOf(t.due_at)]) {
                perDay[keyOf(t.due_at)].dues.push(t);
            }
        });

        events.forEach(e => {
            const first = keyOf(e.starts_at);
            const lastKey = keyOf(minusMinute(e.ends_at));

            keys.filter(k => first <= k && k <= lastKey).forEach(k => {
                const s = minuteOn(e.starts_at, k);

                perDay[k].segs.push({ kind: 'event', item: e, s, e: Math.max(minuteOn(e.ends_at, k), s + 20) });
            });
        });

        // Plage d'heures : 7 h – 19 h par défaut, élargie si besoin
        let startMin = 7 * 60;
        let endMin = 19 * 60;

        keys.forEach(k => perDay[k].segs.forEach(sg => {
            startMin = Math.min(startMin, Math.floor(sg.s / 60) * 60);
            endMin = Math.max(endMin, Math.ceil(sg.e / 60) * 60);
        }));

        endMin = Math.min(1440, endMin);

        const gridHeight = (endMin - startMin) * PX;
        const nowMin = local(new Date().toISOString()).min;

        const head = h('div', { class: 'ag-row ag-head' },
            h('div', {}),
            keys.map(k => h('div', { class: `ag-day${k === today ? ' today' : ''}` },
                h('strong', {}, cap(DAY.format(at(k)))),
                holidays[k] ? h('span', { class: 'tag pr-high' }, `Férié : ${holidays[k]}`) : null,
                absences.filter(a => a.startKey <= k && k <= a.endKey).map(a => h('div', { class: 'ag-note' }, `${multi ? `${a.user} : ` : ''}${a.label}`)))));

        const dueRow = keys.some(k => perDay[k].dues.length)
            ? h('div', { class: 'ag-row ag-due' },
                h('div', { class: 'ag-label' }, 'Échéances'),
                keys.map(k => h('div', { class: 'ag-cell' }, perDay[k].dues.map(t =>
                    h('a', {
                        class: 'ag-chip',
                        href: `#/tache/${t.id}`,
                        style: `border-left-color:${safeColor(t.assignee && t.assignee.color)}`,
                    }, `${TIME.format(new Date(t.due_at))} ${t.title}`)))))
            : null;

        const times = h('div', { class: 'ag-times', style: `height:${gridHeight}px` },
            Array.from({ length: Math.ceil((endMin - startMin) / 60) }, (_, i) =>
                h('span', { style: `top:${i * 60 * PX}px` }, hhmm(startMin + i * 60))));

        const columns = keys.map(k => h('div', { class: 'ag-col', style: `height:${gridHeight}px` },
            layout(perDay[k].segs).map(sg => block(sg, startMin, multi, names)),
            k === today && nowMin >= startMin && nowMin <= endMin ? h('div', { class: 'ag-now', style: `top:${(nowMin - startMin) * PX}px` }) : null));

        const hasAny = keys.some(k => perDay[k].segs.length || perDay[k].dues.length);

        body.replaceChildren(
            h('div', { class: 'grid-wrap' },
                h('div', { class: 'ag', style: `--cols:${keys.length}` },
                    head,
                    dueRow,
                    h('div', { class: 'ag-row ag-body' }, times, columns))),
            hasAny ? null : h('div', { class: 'muted small', style: 'margin-top:8px' }, 'Rien de prévu sur cette période.'),
        );
    }

    // ------------------------------------------------------------ Chargement et affichage

    function redraw() {
        document.body.classList.toggle('wide-agenda', useGrid());

        if (!last) return;

        if (useGrid()) drawGrid(last.data, last.from);
        else drawList(last.data, last.from);
    }

    async function load() {
        const mine = ++token;
        const [from, to] = range();

        body.replaceChildren(h('div', { class: 'loading' }, 'Chargement…'));

        try {
            const res = await api.get('/api/agenda', { from, to, user_ids: state.userIds });

            if (mine !== token) return;

            ctx.cached(res.cached);
            last = { data: res.data, from };
            redraw();
        } catch (e) {
            if (mine !== token) return;

            body.replaceChildren(h('div', { class: 'card error' }, e.message));
        }
    }

    // Passage entre téléphone et grand écran (rotation, redimensionnement)
    const onResize = () => { drawControls(); redraw(); };

    wide.addEventListener('change', onResize);

    drawControls();
    await load();

    return {
        refresh: () => load(),
        destroy() {
            wide.removeEventListener('change', onResize);
            document.body.classList.remove('wide-agenda');
        },
    };
}