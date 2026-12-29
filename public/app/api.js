import { begin } from 'loader';

const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

// Durée maximale d'une requête : au-delà, elle est abandonnée et l'interface est libérée
const TIMEOUT = 30000;
const TIMEOUT_LONG = 300000; // dictée vocale, génération de rapport
const LONG = [/^\/voix\//, /^\/api\/rapports/];

// Fiches de tâche : on prévient le reste de l'application quand l'une d'elles change
const TASK_URL = /^\/api\/taches\/\d+(\/[a-z-]+)?$/;

export class ApiError extends Error {
    constructor(status, body = {}) {
        super(body.message || 'Une erreur est survenue.');
        this.status = status;
        this.code = body.error || null;
        this.context = body.context || null;
    }
}

function query(params = {}) {
    const q = new URLSearchParams();

    for (const [key, value] of Object.entries(params)) {
        if (value === null || value === undefined || value === '') continue;

        if (Array.isArray(value)) value.forEach(v => q.append(`${key}[]`, v));
        else q.append(key, value);
    }

    const s = q.toString();

    return s ? `?${s}` : '';
}

const timeoutError = mutating => new ApiError(0, {
    error: 'timeout',
    message: mutating
        ? 'Le serveur met trop de temps à répondre. Vérifiez si l\'action a été prise en compte avant de la refaire.'
        : 'Le serveur met trop de temps à répondre. Réessayez.',
});

async function request(method, url, body) {
    const mutating = method !== 'GET';

    if (mutating && !navigator.onLine) {
        throw new ApiError(0, { error: 'offline', message: 'Vous êtes hors connexion : reconnectez-vous pour effectuer cette action.' });
    }

    const path = url.split('?')[0];
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), LONG.some(re => re.test(path)) ? TIMEOUT_LONG : TIMEOUT);
    const done = begin(mutating);

    try {
        const isForm = body instanceof FormData;
        let response;

        try {
            response = await fetch(url, {
                method,
                credentials: 'same-origin',
                signal: controller.signal,
                headers: {
                    Accept: 'application/json',
                    ...(isForm ? {} : { 'Content-Type': 'application/json' }), // le navigateur fixe lui-même le type d'un envoi de fichier
                    'X-CSRF-TOKEN': csrf(),
                },
                body: body === undefined ? undefined : (isForm ? body : JSON.stringify(body)),
            });
        } catch (e) {
            if (e && e.name === 'AbortError') throw timeoutError(mutating);

            throw new ApiError(0, { error: 'network', message: 'Serveur injoignable. Vérifiez votre connexion.' });
        }

        let json;

        try {
            json = await response.json();
        } catch {
            if (controller.signal.aborted) throw timeoutError(mutating);

            json = {};
        }

        if (response.ok) {
            json.cached = response.headers.get('X-From-Cache') === '1';

            if (TASK_URL.test(path) && json.data && json.data.id && json.data.status) {
                window.dispatchEvent(new CustomEvent('eden:task', { detail: json.data }));
            }

            return json;
        }

        if (response.status === 401 || response.status === 419) {
            location.href = '/login';
        }

        if (response.status === 403 && json.error === 'password_change_required') {
            location.href = '/mot-de-passe';
        }

        if (response.status === 422 && json.errors) {
            const first = Object.values(json.errors).flat()[0];

            throw new ApiError(422, { error: 'validation', message: first || json.message });
        }

        throw new ApiError(response.status, json);
    } finally {
        clearTimeout(timer);
        done(); // la barre et les boutons sont toujours libérés
    }
}

export const api = {
    get: (url, params) => request('GET', url + query(params)),
    post: (url, body = {}) => request('POST', url, body),
    put: (url, body = {}) => request('PUT', url, body),
    patch: (url, body = {}) => request('PATCH', url, body),
    del: (url, body) => request('DELETE', url, body),
};