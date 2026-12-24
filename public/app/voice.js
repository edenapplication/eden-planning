/** La dictée exige une connexion sécurisée (HTTPS, ou localhost / 127.0.0.1). */
export const canRecord = () => !!(
    window.isSecureContext && navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder
);

function pickMime() {
    const options = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];

    return options.find(m => window.MediaRecorder && MediaRecorder.isTypeSupported(m)) || '';
}

/**
 * Démarre l'enregistrement. Retourne { stop, cancel, finished } ;
 * `finished` donne le fichier audio (ou null si annulé).
 * Lève une erreur si le micro est refusé.
 */
export async function startRecording({ maxSeconds = 60, onTick } = {}) {
    const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    const mime = pickMime();
    const recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
    const chunks = [];
    let seconds = 0;
    let timer = null;
    let cancelled = false;
    let finish;

    const finished = new Promise(resolve => { finish = resolve; });

    recorder.ondataavailable = e => { if (e.data && e.data.size) chunks.push(e.data); };
    recorder.onstop = () => {
        clearInterval(timer);
        stream.getTracks().forEach(t => t.stop());
        finish(cancelled ? null : new Blob(chunks, { type: recorder.mimeType || mime || 'audio/webm' }));
    };

    const stop = () => { if (recorder.state === 'recording') recorder.stop(); };

    timer = setInterval(() => {
        seconds += 1;

        if (onTick) onTick(seconds);
        if (seconds >= maxSeconds) stop();
    }, 1000);

    recorder.start();

    return { stop, cancel() { cancelled = true; stop(); }, finished };
}

/** Prépare l'envoi d'un enregistrement (multipart). */
export function audioForm(blob, extra = {}) {
    const form = new FormData();
    const ext = blob.type.includes('mp4') ? 'm4a' : blob.type.includes('ogg') ? 'ogg' : 'webm';

    form.append('audio', blob, `dictee.${ext}`);
    Object.entries(extra).forEach(([key, value]) => { if (value !== null && value !== undefined) form.append(key, value); });

    return form;
}