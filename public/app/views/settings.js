import { api } from 'api';
import { h, toast, confirmDialog } from 'ui';
import { pushStatus, enablePush, disablePush, isIOS, isStandalone } from 'push';
import { soundEnabled, setSoundEnabled, playAlarm, unlockAudio } from 'alerts';

export async function render(root, params, ctx) {
    ctx.setTitle('Réglages', '#/');

    const [prefsRes, push] = await Promise.all([api.get('/api/notifications/preferences'), pushStatus()]);
    const prefs = prefsRes.data;
    ctx.cached(prefsRes.cached);

    const u = ctx.user;

    // ---- Notifications push
    const pushBox = h('div', {});

    function drawPush(status) {
        const message = !status.supported
            ? (status.reason === 'ios-install'
                ? 'Sur iPhone, installez d\'abord l\'application : Partager, puis « Sur l\'écran d\'accueil ». Ouvrez-la ensuite depuis l\'icône.'
                : 'Ce navigateur ne gère pas les notifications.')
            : status.permission === 'denied'
                ? 'Notifications bloquées : autorisez-les dans les réglages du navigateur pour ce site.'
                : status.subscribed ? 'Activées sur cet appareil.' : 'Désactivées sur cet appareil.';

        const buttons = [];

        if (status.supported && status.permission !== 'denied') {
            buttons.push(status.subscribed
                ? h('button', { class: 'btn small', onclick: async () => { await disablePush(); drawPush(await pushStatus()); toast('Notifications désactivées sur cet appareil.'); } }, 'Désactiver')
                : h('button', { class: 'btn primary small', onclick: async e => {
                    e.currentTarget.disabled = true;

                    try {
                        await enablePush();
                        toast('Notifications activées.', 'success');
                    } catch (err) {
                        toast(err.message || 'Activation impossible.', 'error');
                    }

                    drawPush(await pushStatus());
                } }, 'Activer sur cet appareil'));
        }

        if (status.supported && status.subscribed) {
            buttons.push(h('button', { class: 'btn small', onclick: async () => {
                try { await api.post('/api/notifications/test'); toast('Notification de test envoyée.', 'success'); }
                catch (err) { toast(err.message, 'error'); }
            } }, 'Envoyer un test'));
        }

        pushBox.replaceChildren(h('p', { class: 'small' }, message), h('div', { class: 'actions' }, buttons));
    }

    drawPush(push);

    // ---- Bannière flottante : guide de réglage et test différé
    const android = /android/i.test(navigator.userAgent);
    const ios = isIOS();

    const steps = items => h('ol', { class: 'small', style: 'padding-left:20px;margin:6px 0' }, items.map(t => h('li', { style: 'margin:3px 0' }, t)));

    const androidGuide = h('div', {},
        h('strong', { class: 'small' }, 'Sur Android'),
        steps([
            'Activez d\'abord les notifications sur cet appareil (carte ci-dessus).',
            'Réglages du téléphone, Applications, EDEN Planning (ou Chrome), Notifications : ouvrez la catégorie d\'EDEN Planning et réglez l\'importance sur « Urgent » ou « Afficher en fenêtre contextuelle ».',
            'Même endroit ou menu Batterie : choisissez « Sans restriction » et autorisez l\'activité en arrière-plan. Sur Tecno, Infinix, Xiaomi ou Samsung, ces téléphones retardent sinon les alertes (menu « Démarrage automatique » ou « Gestion des applications »).',
            'Vérifiez que « Ne pas déranger » est désactivé, ou qu\'il autorise EDEN Planning.',
        ]));

    const iosGuide = h('div', {},
        h('strong', { class: 'small' }, 'Sur iPhone (iOS 16.4 ou plus)'),
        steps([
            'L\'application doit être installée sur l\'écran d\'accueil (Partager, « Sur l\'écran d\'accueil »), puis ouverte depuis son icône.',
            'Réglages de l\'iPhone, Notifications, EDEN Planning : autorisez les notifications, cochez « Écran verrouillé », « Centre de notifications » et « Bandeaux », puis choisissez le style « Persistant » et activez « Pastilles ».',
            'Les modes de concentration (Ne pas déranger, Travail…) peuvent masquer les alertes : autorisez EDEN Planning dans ces modes.',
        ]));

    const delayed = h('button', { class: 'btn small', type: 'button' }, 'Tester dans 15 secondes');

    delayed.addEventListener('click', async () => {
        try {
            await api.post('/api/notifications/test-differe', { delay: 15 });
            toast('Test lancé : quittez l\'application ou verrouillez l\'écran, la notification arrive dans 15 secondes.', 'success');
        } catch (err) {
            toast(err.message, 'error');
        }
    });

    const headsUp = h('section', { class: 'card' },
        h('p', { class: 'small' }, 'Pour qu\'une alerte s\'affiche en bannière flottante au-dessus des autres applications, même quand EDEN Planning est fermée, le téléphone doit l\'autoriser. C\'est un réglage du téléphone, à faire une fois :'),
        ios ? [iosGuide, android ? null : null] : (android ? [androidGuide] : [androidGuide, iosGuide]),
        h('div', { class: 'actions' }, delayed),
        h('p', { class: 'muted small' }, 'Le test exige que les notifications soient activées sur cet appareil.'));

    // ---- Son des alertes (propre à cet appareil)
    const sound = h('input', { type: 'checkbox', checked: soundEnabled() });

    sound.addEventListener('change', () => setSoundEnabled(sound.checked));

    const soundTest = h('button', { class: 'btn small', type: 'button' }, 'Tester le son');

    soundTest.addEventListener('click', async () => {
        await unlockAudio();
        playAlarm({ force: true });
    });

    // ---- Préférences
    const quietStart = h('input', { type: 'time', value: prefs.quiet_start || '' });
    const quietEnd = h('input', { type: 'time', value: prefs.quiet_end || '' });
    const muted = prefs.mutable_types.map(t => ({
        value: t.value,
        label: t.label,
        input: h('input', { type: 'checkbox', checked: prefs.muted_types.includes(t.value) }),
    }));

    const save = h('button', { class: 'btn primary', type: 'button' }, 'Enregistrer les préférences');

    save.addEventListener('click', async () => {
        const start = quietStart.value;
        const end = quietEnd.value;

        if ((start && !end) || (!start && end)) {
            toast('Indiquez le début et la fin de la plage de silence, ou aucun des deux.', 'error');

            return;
        }

        save.disabled = true;

        try {
            await api.put('/api/notifications/preferences', {
                quiet_start: start || null,
                quiet_end: end || null,
                muted_types: muted.filter(m => m.input.checked).map(m => m.value),
            });
            toast('Préférences enregistrées.', 'success');
        } catch (e) {
            toast(e.message, 'error');
        } finally {
            save.disabled = false;
        }
    });

    // ---- Installation
    const installBox = h('div', {});

    if (isStandalone()) {
        installBox.append(h('p', { class: 'small' }, 'L\'application est installée sur cet appareil.'));
    } else if (window.__installPrompt) {
        installBox.append(h('button', { class: 'btn primary small', onclick: async () => {
            window.__installPrompt.prompt();
            await window.__installPrompt.userChoice;
            window.__installPrompt = null;
        } }, 'Installer l\'application'));
    } else {
        installBox.append(h('p', { class: 'small muted' }, ios
            ? 'Dans Safari : Partager, puis « Sur l\'écran d\'accueil ».'
            : 'Dans le menu du navigateur : « Installer l\'application » ou « Ajouter à l\'écran d\'accueil ». Cela exige une connexion sécurisée (HTTPS).'));
    }

    // ---- Déconnexion (efface les données conservées sur l'appareil)
    async function logout() {
        const ok = await confirmDialog({ title: 'Se déconnecter', message: 'Les données conservées pour le mode hors connexion seront effacées de cet appareil.', confirm: 'Se déconnecter' });

        if (!ok) return;

        try {
            const registration = await navigator.serviceWorker.getRegistration();

            if (registration && registration.active) registration.active.postMessage({ type: 'clear-api-cache' });

            await caches.delete('eden-api');
        } catch {
            // sans gravité
        }

        const form = h('form', { method: 'POST', action: '/logout', hidden: true },
            h('input', { type: 'hidden', name: '_token', value: document.querySelector('meta[name="csrf-token"]').content }));

        document.body.append(form);
        form.submit();
    }

    root.replaceChildren(
        h('section', { class: 'card' },
            h('strong', {}, u.name),
            h('div', { class: 'muted small' }, [u.job_title, u.service].filter(Boolean).join(' · ') || 'Collaborateur'),
            h('div', { class: 'muted small' }, `Niveau hiérarchique ${u.hierarchy_level} · Heure de ${u.timezone}`)),

        h('h3', {}, 'Notifications sur cet appareil'),
        h('section', { class: 'card' }, pushBox),

        h('h3', {}, 'Bannière au-dessus des autres applications'),
        headsUp,

        h('h3', {}, 'Son des alertes'),
        h('section', { class: 'card' },
            h('label', { class: 'check' }, sound, 'Son et vibration pour les alertes horaires (application ouverte)'),
            h('p', { class: 'muted small' }, 'Début imminent, démarrage automatique, fin imminente, rappel d\'événement. Ce réglage est propre à cet appareil. Le navigateur n\'autorise le son qu\'après un premier toucher dans la page.'),
            h('div', { class: 'sound-row' }, soundTest)),

        h('h3', {}, 'Préférences de notification'),
        h('section', { class: 'card form' },
            h('div', { class: 'row' },
                h('div', { class: 'field', style: 'flex:1' }, h('label', {}, 'Silence de'), quietStart),
                h('div', { class: 'field', style: 'flex:1' }, h('label', {}, 'à'), quietEnd)),
            h('p', { class: 'muted small' }, 'Pendant la plage de silence, les alertes restent dans la liste mais ne s\'affichent pas sur l\'écran (sauf tâches urgentes).'),
            h('label', {}, 'Ne pas m\'alerter pour :'),
            h('div', { class: 'checks' }, muted.map(m => h('label', { class: 'check' }, m.input, m.label))),
            h('div', { class: 'actions' }, save)),

        h('h3', {}, 'Application'),
        h('section', { class: 'card' }, installBox),

        h('h3', {}, 'Compte'),
        h('section', { class: 'card' },
            h('div', { class: 'actions' },
                h('a', { class: 'btn', href: '/mot-de-passe' }, 'Changer le mot de passe'),
                h('button', { class: 'btn danger-o', type: 'button', onclick: logout }, 'Se déconnecter'))),
    );
}