const KEY = 'eden.sound';
const ALARMS = new Set(['task_auto_started', 'task_start_soon', 'task_ending_soon', 'event_reminder']);
const handled = new Set();
let audioCtx = null;

export const isAlarmType = type => ALARMS.has(type);

/** Évite de jouer deux fois l'alarme d'une même notification (push puis consultation). */
export function claim(id) {
    if (id === null || id === undefined) return true;
    if (handled.has(id)) return false;

    handled.add(id);

    return true;
}

export function soundEnabled() {
    try {
        return localStorage.getItem(KEY) !== 'off';
    } catch {
        return true;
    }
}

export function setSoundEnabled(on) {
    try {
        localStorage.setItem(KEY, on ? 'on' : 'off');
    } catch {
        // stockage indisponible : sans gravité
    }
}

function context() {
    if (audioCtx) return audioCtx;

    const AC = window.AudioContext || window.webkitAudioContext;

    if (!AC) return null;

    audioCtx = new AC();

    return audioCtx;
}

/** À appeler pendant un geste de l'utilisateur : les navigateurs interdisent le son avant. */
export async function unlockAudio() {
    const c = context();

    if (c && c.state === 'suspended') {
        try {
            await c.resume();
        } catch {
            // refusé : on réessaiera au prochain geste
        }
    }

    return c;
}

/** Débloque le son dès le premier toucher ou clic dans la page. */
export function armUnlock() {
    const events = ['pointerdown', 'keydown', 'touchstart'];

    const unlock = async () => {
        const c = await unlockAudio();

        if (c && c.state === 'running') events.forEach(e => window.removeEventListener(e, unlock));
    };

    events.forEach(e => window.addEventListener(e, unlock, { passive: true }));
}

export function playAlarm({ force = false } = {}) {
    if (!force && !soundEnabled()) return;

    if (navigator.vibrate) {
        try {
            navigator.vibrate([200, 100, 200, 100, 200]);
        } catch {
            // vibration non prise en charge
        }
    }

    const c = context();

    if (!c || c.state !== 'running') return;

    const start = c.currentTime + 0.02;

    [0, 0.45, 0.9].forEach(offset => {
        const osc = c.createOscillator();
        const gain = c.createGain();

        osc.type = 'sine';
        osc.frequency.value = 880;
        gain.gain.setValueAtTime(0.0001, start + offset);
        gain.gain.exponentialRampToValueAtTime(0.3, start + offset + 0.03);
        gain.gain.exponentialRampToValueAtTime(0.0001, start + offset + 0.35);
        osc.connect(gain);
        gain.connect(c.destination);
        osc.start(start + offset);
        osc.stop(start + offset + 0.4);
    });
}