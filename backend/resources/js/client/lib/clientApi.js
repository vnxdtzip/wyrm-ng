// Thin fetch wrapper for the client portal API (/api/v1/client).
//
// Auth is a UUID bearer token (the client's single login secret), kept in
// memory here and set from clientAuth. No cookies are sent, so there is no CSRF
// token and no session — the server excepts this path from CSRF.

const BASE = '/api/v1/client';

let token = null;
let unauthorizedHandler = null;

export function setToken(value) {
    token = value || null;
}

export function onUnauthorized(handler) {
    unauthorizedHandler = handler;
}

export class ClientApiError extends Error {
    constructor(status, body) {
        super(body?.message || body?.error || `HTTP ${status}`);
        this.status = status;
        this.body = body;
        this.errors = body?.errors ?? {};
    }

    field(name) {
        return this.errors[name]?.[0] ?? null;
    }
}

export async function api(path, { method = 'GET', body, query, auth = true } = {}) {
    const url = new URL(BASE + path, window.location.origin);
    for (const [key, value] of Object.entries(query ?? {})) {
        if (value !== undefined && value !== null && value !== '') {
            url.searchParams.set(key, Array.isArray(value) ? value.join(',') : value);
        }
    }

    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (auth && token) headers.Authorization = `Bearer ${token}`;

    const response = await fetch(url, {
        method,
        headers,
        credentials: 'omit',
        body: body !== undefined ? JSON.stringify(body) : undefined,
    });

    if (response.status === 204) return null;
    const data = await response.json().catch(() => null);

    if (!response.ok) {
        if (response.status === 401 && auth && unauthorizedHandler) unauthorizedHandler();
        throw new ClientApiError(response.status, data);
    }
    return data;
}
