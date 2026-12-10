// Formatting helpers (pt-BR number/date formatting, browser time zone).

const dateTimeFmt = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'medium' });
const dateFmt = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short' });
const numberFmt = new Intl.NumberFormat('pt-BR');

export const DASH = '—';

export function dateTime(value) {
    return value ? dateTimeFmt.format(new Date(value)) : DASH;
}

export function date(value) {
    return value ? dateFmt.format(new Date(value)) : DASH;
}

export function number(value) {
    return value === null || value === undefined ? DASH : numberFmt.format(value);
}

/** "12 s ago", "3 min ago", "in 2 h" — relative to `now` (ms). */
export function relative(value, now = Date.now()) {
    if (!value) return DASH;
    const diff = Math.round((new Date(value).getTime() - now) / 1000);
    const abs = Math.abs(diff);
    let text;
    if (abs < 5) return 'now';
    if (abs < 60) text = `${abs} s`;
    else if (abs < 3600) text = `${Math.floor(abs / 60)} min`;
    else if (abs < 86400) text = `${Math.floor(abs / 3600)} h`;
    else text = `${Math.floor(abs / 86400)} d`;
    return diff < 0 ? `${text} ago` : `in ${text}`;
}

/** 93784 → "1 d 2 h", 4500 → "1 h 15 min", 45 → "45 s". */
export function duration(seconds) {
    if (seconds === null || seconds === undefined) return DASH;
    const s = Math.max(0, Math.floor(seconds));
    const d = Math.floor(s / 86400);
    const h = Math.floor((s % 86400) / 3600);
    const m = Math.floor((s % 3600) / 60);
    if (d > 0) return `${d} d ${h} h`;
    if (h > 0) return `${h} h ${m} min`;
    if (m > 0) return `${m} min ${s % 60} s`;
    return `${s} s`;
}

export function bytes(value) {
    if (value === null || value === undefined) return DASH;
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let n = value;
    let i = 0;
    while (n >= 1024 && i < units.length - 1) {
        n /= 1024;
        i += 1;
    }
    return `${new Intl.NumberFormat('pt-BR', { maximumFractionDigits: i === 0 ? 0 : 1 }).format(n)} ${units[i]}`;
}

export function coords(lat, lon) {
    if (lat === null || lat === undefined || lon === null || lon === undefined) return DASH;
    return `${Number(lat).toFixed(5)}, ${Number(lon).toFixed(5)}`;
}

/** ISO string → value for <input type="datetime-local"> (local time). */
export function toLocalInput(value) {
    if (!value) return '';
    const d = new Date(value);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

/** <input type="datetime-local"> value → ISO string (UTC) or null. */
export function fromLocalInput(value) {
    return value ? new Date(value).toISOString() : null;
}

/** Bytes in a fixed unit: bytesIn(1536, 'KB') → "1,5 KB" (spec §8.2: KB, MB and GB). */
export function bytesIn(value, unit) {
    if (value === null || value === undefined) return DASH;
    const power = { KB: 1, MB: 2, GB: 3, TB: 4 }[unit] ?? 0;
    return `${new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 }).format(value / 1024 ** power)} ${unit}`;
}

/** 90 → "1 h 30 min", 10080 → "7 days". */
export function minutesLabel(minutes) {
    if (minutes % 1440 === 0) return `${minutes / 1440} ${minutes === 1440 ? 'day' : 'days'}`;
    if (minutes % 60 === 0) return `${minutes / 60} h`;
    if (minutes > 60) return `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
    return `${minutes} min`;
}
