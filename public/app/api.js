const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content ?? '';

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

async function request(method, url, body) {
    if (method !== 'GET' && !navigator.onLine) {
        throw new ApiError(0, { error: 'offline', message: 'Vous êtes hors connexion : reconnectez-vous pour effectuer cette action.' });
    }

    const isForm = body instanceof FormData;
    let response;

    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(isForm ? {} : { 'Content-Type': 'application/json' }), // le navigateur fixe lui-même le type d'un envoi de fichier
                'X-CSRF-TOKEN': csrf(),
            },
            body: body === undefined ? undefined : (isForm ? body : JSON.stringify(body)),
        });
    } catch {
        throw new ApiError(0, { error: 'network', message: 'Serveur injoignable. Vérifiez votre connexion.' });
    }

    const json = await response.json().catch(() => ({}));

    if (response.ok) {
        json.cached = response.headers.get('X-From-Cache') === '1';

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
}

export const api = {
    get: (url, params) => request('GET', url + query(params)),
    post: (url, body = {}) => request('POST', url, body),
    put: (url, body = {}) => request('PUT', url, body),
    patch: (url, body = {}) => request('PATCH', url, body),
    del: (url, body) => request('DELETE', url, body),
};