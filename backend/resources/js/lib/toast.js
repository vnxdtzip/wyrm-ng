import { reactive } from 'vue';

export const toasts = reactive([]);
let nextId = 1;

function push(kind, message, timeout = 4500) {
    const id = nextId++;
    toasts.push({ id, kind, message });
    setTimeout(() => dismiss(id), timeout);
}

export function dismiss(id) {
    const index = toasts.findIndex((t) => t.id === id);
    if (index !== -1) toasts.splice(index, 1);
}

export const toast = {
    success: (message) => push('success', message),
    error: (message) => push('error', message, 7000),
};

/** Toast for a failed API call (validation errors are shown on the form instead). */
export function toastError(error, fallback = 'Could not complete the operation.') {
    if (error?.status === 422) return;
    toast.error(error?.message && error.status !== 500 ? error.message : fallback);
}
