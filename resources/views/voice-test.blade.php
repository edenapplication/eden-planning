<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Test dictée — EDEN Planning</title>
</head>
<body>
    <h1>Test de la dictée</h1>
    <p>Le micro exige HTTPS, ou http://127.0.0.1 en local. Durée maximale : 60 secondes.</p>

    <button id="rec" type="button">Dicter la demande</button>
    <span id="state"></span>

    <section id="comp" hidden>
        <h2>Informations manquantes</h2>
        <ul id="questions"></ul>
        <button id="recComp" type="button">Répondre à voix</button>
        <input id="txt" placeholder="ou répondez par écrit" size="30">
        <button id="sendTxt" type="button">Envoyer</button>
    </section>

    <h2>Résultat</h2>
    <pre id="out" style="white-space: pre-wrap;"></pre>

    <script>
        const csrf = document.querySelector('meta[name=csrf-token]').content;
        const headers = { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' };
        const state = document.getElementById('state');
        const out = document.getElementById('out');
        const comp = document.getElementById('comp');
        const list = document.getElementById('questions');
        let voiceId = null;
        let active = null;

        function pickMime() {
            const options = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];
            return options.find(m => window.MediaRecorder && MediaRecorder.isTypeSupported(m)) || '';
        }

        // Premier clic : démarre et attend la fin ; second clic : arrête
        async function toggleRecord(button, idleLabel) {
            if (active) { active.recorder.stop(); return null; }

            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            const mime = pickMime();
            const recorder = new MediaRecorder(stream, mime ? { mimeType: mime } : undefined);
            const chunks = [];

            return new Promise(resolve => {
                recorder.ondataavailable = e => e.data.size && chunks.push(e.data);
                recorder.onstop = () => {
                    stream.getTracks().forEach(t => t.stop());
                    clearTimeout(active.timer);
                    active = null;
                    button.textContent = idleLabel;
                    resolve(new Blob(chunks, { type: recorder.mimeType || mime || 'audio/webm' }));
                };
                active = { recorder, timer: setTimeout(() => recorder.state === 'recording' && recorder.stop(), 60000) };
                recorder.start();
                button.textContent = 'Arrêter';
            });
        }

        function show(json) {
            out.textContent = JSON.stringify(json, null, 2);
            if (json.id) voiceId = json.id;
            const questions = json.questions || {};
            const keys = Object.keys(questions);
            list.innerHTML = '';
            keys.forEach(k => {
                const li = document.createElement('li');
                li.textContent = questions[k];
                list.appendChild(li);
            });
            comp.hidden = !(json.id && keys.length);
        }

        async function post(url, form, isJson = false) {
            state.textContent = 'Analyse en cours…';
            try {
                const res = await fetch(url, {
                    method: 'POST',
                    headers: isJson ? { ...headers, 'Content-Type': 'application/json' } : headers,
                    body: isJson ? JSON.stringify(form) : form,
                });
                show(await res.json());
            } catch (e) {
                out.textContent = 'Erreur réseau : ' + e;
            }
            state.textContent = '';
        }

        function audioForm(blob) {
            const form = new FormData();
            form.append('audio', new Blob([blob], { type: blob.type }), 'dictee.' + (blob.type.includes('mp4') ? 'm4a' : 'webm'));
            form.append('language', 'fr');
            return form;
        }

        document.getElementById('rec').addEventListener('click', async e => {
            try {
                const blob = await toggleRecord(e.target, 'Dicter la demande');
                if (blob) await post('{{ route('voice.transcribe') }}', audioForm(blob));
            } catch (err) { state.textContent = 'Micro refusé ou indisponible.'; }
        });

        document.getElementById('recComp').addEventListener('click', async e => {
            if (!voiceId) return;
            try {
                const blob = await toggleRecord(e.target, 'Répondre à voix');
                if (blob) await post('{{ url('/voix') }}/' + voiceId + '/completer', audioForm(blob));
            } catch (err) { state.textContent = 'Micro refusé ou indisponible.'; }
        });

        document.getElementById('sendTxt').addEventListener('click', async () => {
            const input = document.getElementById('txt');
            if (!voiceId || !input.value.trim()) return;
            await post('{{ url('/voix') }}/' + voiceId + '/completer', { text: input.value }, true);
            input.value = '';
        });
    </script>
</body>
</html>