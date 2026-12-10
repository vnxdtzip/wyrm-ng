// Client portal auth state. The UUID is the single login secret: it lives in
// localStorage so a refresh keeps the client signed in, and is never sent
// anywhere but the Authorization header of /api/v1/client requests.

import { reactive } from 'vue';
import { api, setToken } from './clientApi';

const STORAGE_KEY = 'wyrm_client_uuid';

export const clientAuth = reactive({
    uuid: localStorage.getItem(STORAGE_KEY) || null,
    me: null,
    checked: false,
});

setToken(clientAuth.uuid);

/** Validate a UUID by loading /me; on success, persist it and keep the data. */
export async function signIn(uuid) {
    const trimmed = (uuid || '').trim();
    setToken(trimmed);
    const res = await api('/me'); // throws on 401 → invalid UUID
    clientAuth.uuid = trimmed;
    clientAuth.me = res.data;
    clientAuth.checked = true;
    localStorage.setItem(STORAGE_KEY, trimmed);
    return res.data;
}

export function signOut() {
    clientAuth.uuid = null;
    clientAuth.me = null;
    setToken(null);
    localStorage.removeItem(STORAGE_KEY);
}

/** Load /me for the stored UUID (used by the router guard on first navigation). */
export async function loadMe() {
    clientAuth.checked = true;
    if (!clientAuth.uuid) {
        clientAuth.me = null;
        return null;
    }
    setToken(clientAuth.uuid);
    try {
        const res = await api('/me');
        clientAuth.me = res.data;
        return res.data;
    } catch {
        signOut();
        return null;
    }
}

export async function refreshMe() {
    if (!clientAuth.uuid) return null;
    const res = await api('/me');
    clientAuth.me = res.data;
    return res.data;
}
