import { reactive } from 'vue';
import { api, refreshCsrfCookie } from './api';

export const auth = reactive({
    user: null,
    checked: false,
});

export const ROLE_LABELS = {
    ADMIN: 'Administrator',
    OPERATOR: 'Operator',
    VIEWER: 'Read-only',
};

export async function loadUser() {
    try {
        auth.user = (await api('/auth/me')).data;
    } catch {
        auth.user = null;
    }
    auth.checked = true;
    return auth.user;
}

export async function login(email, password) {
    await refreshCsrfCookie();
    const result = await api('/auth/session', { method: 'POST', body: { email, password } });
    auth.user = result.user;
    auth.checked = true;
}

export async function logout() {
    try {
        await api('/auth/logout', { method: 'POST' });
    } finally {
        auth.user = null;
    }
}

/** OPERATOR and ADMIN can change things; VIEWER only reads. */
export function canWrite() {
    return auth.user?.role === 'ADMIN' || auth.user?.role === 'OPERATOR';
}
