// Thin fetch wrapper for /api/v1/admin.
//
// The panel authenticates with Laravel's session cookie (Sanctum SPA mode):
// cookies go with every same-origin request and the CSRF token is echoed from
// the XSRF-TOKEN cookie, so no bearer token ever lives in JavaScript.

const BASE = '/api/v1/admin';

export class ApiError extends Error {
    constructor(status, body) {
        super(body?.message || body?.error || `HTTP ${status}`);
        this.status = status;
        this.body = body;
        this.errors = body?.errors ?? {};
    }

    /** First validation message for a field, if any. */
    field(name) {
        return this.errors[name]?.[0] ?? null;
    }
}

let unauthorizedHandler = null;

export function onUnauthorized(handler) {
    unauthorizedHandler = handler;
}

function xsrfToken() {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : null;
}

export async function refreshCsrfCookie() {
    await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
}

async function send(path, { method = 'GET', body, query } = {}) {
    const url = new URL(BASE + path, window.location.origin);
    for (const [key, value] of Object.entries(query ?? {})) {
        if (value !== undefined && value !== null && value !== '') {
            url.searchParams.set(key, Array.isArray(value) ? value.join(',') : value);
        }
    }

    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    const token = xsrfToken();
    if (token) headers['X-XSRF-TOKEN'] = token;

    return fetch(url, {
        method,
        headers,
        credentials: 'same-origin',
        body: body !== undefined ? JSON.stringify(body) : undefined,
    });
}

export async function api(path, options = {}) {
    let response = await send(path, options);

    // 419 = CSRF token expired (e.g. after a long idle tab): refresh once.
    if (response.status === 419) {
        await refreshCsrfCookie();
        response = await send(path, options);
    }

    if (response.status === 204) return null;
    const data = await response.json().catch(() => null);

    if (!response.ok) {
        if (response.status === 401 && unauthorizedHandler && !path.startsWith('/auth/')) {
            unauthorizedHandler();
        }
        throw new ApiError(response.status, data);
    }
    return data;
}

/** Fetches every page of a paginated list endpoint (for small collections). */
export async function fetchAll(path, query = {}) {
    const items = [];
    let page = 1;
    for (;;) {
        const result = await api(path, { query: { ...query, per_page: 100, page } });
        items.push(...result.data);
        if (!result.meta || page >= result.meta.last_page) return items;
        page += 1;
    }
}
