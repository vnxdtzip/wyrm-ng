// Tiny i18n for the client portal (landing + /app). Portuguese is the default;
// English is the source language, so a string with no pt entry renders its own
// English text — en mode never needs a lookup and can't break. The choice is
// stored per-browser in localStorage. No dependency: t() reads the reactive
// `locale`, so any `{{ t('…') }}` in a template re-renders when it changes.
import { ref } from 'vue';
import { PT } from './pt';

const KEY = 'wyrm_locale';
const stored = typeof localStorage !== 'undefined' ? localStorage.getItem(KEY) : null;

export const locale = ref(stored === 'en' ? 'en' : 'pt'); // pt is the default

function applyLang(l) {
    if (typeof document !== 'undefined') {
        document.documentElement.lang = l === 'en' ? 'en' : 'pt-BR';
    }
}
applyLang(locale.value);

export function setLocale(l) {
    locale.value = l === 'en' ? 'en' : 'pt';
    applyLang(locale.value);
    try {
        localStorage.setItem(KEY, locale.value);
    } catch {
        /* ignore storage errors */
    }
}

/**
 * Translate an English source string. `vars` fills {name} placeholders.
 * pt: dictionary lookup, falling back to the English source if absent.
 * en: the source string itself.
 */
export function t(source, vars) {
    let out = locale.value === 'en' ? source : PT[source] ?? source;
    if (vars) {
        for (const k of Object.keys(vars)) {
            out = out.replaceAll(`{${k}}`, vars[k]);
        }
    }
    return out;
}

/**
 * Localize a shared status map ({CODE: {label, hint, color, icon}}) for the
 * client without mutating it (the admin panel keeps the English original).
 * Call inside a computed so it re-runs when the locale changes.
 */
export function localizeMap(map) {
    const out = {};
    for (const code of Object.keys(map)) {
        const entry = map[code];
        out[code] = { ...entry, label: t(entry.label), hint: entry.hint ? t(entry.hint) : entry.hint };
    }
    return out;
}
