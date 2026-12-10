<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Cpu, Gauge, Globe, Info, KeyRound, Network, Search, Shuffle, Tag } from 'lucide-vue-next';
import { api, fetchAll } from '@/lib/api';
import { live } from '@/lib/live';
import { bytes } from '@/lib/format';
import { DEVICE_STATUS, OFFLINE_POLICIES, ROTATION_MODES } from '@/lib/status';
import { toast, toastError } from '@/lib/toast';
import StatusBadge from '@/components/StatusBadge.vue';
import CredentialsModal from '@/components/CredentialsModal.vue';

const props = defineProps({ id: { type: String, default: null } });
const route = useRoute();
const router = useRouter();

const isEdit = computed(() => props.id !== null);

const settings = ref(null);
const eligible = ref([]);
const devices = ref([]);
const clients = ref([]);
const original = ref(null);
const ready = ref(false);
const saving = ref(false);
const errors = ref({});
const issued = ref(null); // { credentials, account } after creation

const MB = 1024 ** 2;
const GB = 1024 ** 3;

const form = reactive({
    description: '',
    client_id: '',
    selection_mode: route.query.modo === 'FIXED' ? 'FIXED' : 'RANDOM_POOL',
    fixed_device_id: '',
    offline_policy: 'REJECT',
    pool_scope: 'ALL',
    device_ids: [],
    excluded_device_ids: [],
    rotation_mode: 'RANDOM',
    sticky_minutes: 10,
    max_sessions_per_device: '',

    // Data package (upload + download). No time validity.
    data: 10 * GB, // preset bytes | 'custom'
    data_amount: 2,
    data_unit: GB,
    max_concurrent_sessions: '',

    ports: '',
    allowed_hosts: '',
    blocked_hosts: '',

    status: 'ACTIVE',
    password_length: 24,
    password_symbols: false,
});

// ---- Loading -----------------------------------------------------------------
onMounted(async () => {
    try {
        const [s, e, d, c] = await Promise.all([
            api('/proxy/settings'),
            api('/proxy/eligible-devices'),
            fetchAll('/devices'),
            fetchAll('/clients'),
        ]);
        settings.value = s.data;
        eligible.value = e.data;
        devices.value = d;
        clients.value = c;
        form.password_length = s.data.password.default_length;
        if (route.query.cliente) form.client_id = String(route.query.cliente);
        if (route.query.dispositivo) form.fixed_device_id = String(route.query.dispositivo);
        // Approving a client's proxy request pre-fills the requested allowance.
        if (route.query.gb) {
            const bytes = Math.round(Number(route.query.gb)) * GB;
            if (bytes > 0) {
                if (settings.value.data_presets_bytes.includes(bytes)) form.data = bytes;
                else {
                    form.data = 'custom';
                    form.data_unit = GB;
                    form.data_amount = Number(route.query.gb);
                }
            }
        }
        if (isEdit.value) fillFromAccount((await api(`/proxy-accounts/${props.id}`)).data);
        ready.value = true;
        live.lastUpdated = Date.now();
        live.failing = false;
    } catch (e) {
        toastError(e, 'Could not load the form.');
    }
});

function fillFromAccount(a) {
    original.value = a;
    form.description = a.description ?? '';
    form.client_id = a.client ? String(a.client.id) : '';
    form.selection_mode = a.selection_mode;
    form.fixed_device_id = a.fixed_device ? String(a.fixed_device.id) : '';
    form.offline_policy = a.offline_policy ?? 'REJECT';
    if (a.pool) {
        form.pool_scope = a.pool.scope;
        form.device_ids = (a.pool.devices ?? []).map((d) => d.id);
        form.excluded_device_ids = (a.pool.excluded_devices ?? []).map((d) => d.id);
        form.rotation_mode = a.pool.rotation_mode;
        form.sticky_minutes = a.pool.sticky_session_seconds ? Math.round(a.pool.sticky_session_seconds / 60) : 10;
        form.max_sessions_per_device = a.pool.max_sessions_per_device ?? '';
    }

    const l = a.limits;
    const limit = l.max_total_bytes;
    if (settings.value.data_presets_bytes.includes(limit)) form.data = limit;
    else {
        form.data = 'custom';
        form.data_unit = limit % GB === 0 || limit >= GB ? GB : MB;
        form.data_amount = Math.round((limit / form.data_unit) * 100) / 100;
    }
    form.max_concurrent_sessions = l.max_concurrent_sessions ?? '';

    const p = a.destination_policy;
    form.ports = p.allowed_ports ? p.allowed_ports.join(', ') : '';
    form.allowed_hosts = (p.allowed_hosts ?? []).join('\n');
    form.blocked_hosts = (p.blocked_hosts ?? []).join('\n');
}

// ---- Derived -----------------------------------------------------------------
const isFixed = computed(() => form.selection_mode === 'FIXED');
const deviceFilter = ref('');
const filteredDevices = computed(() => {
    const term = deviceFilter.value.trim().toLowerCase();
    if (!term) return devices.value;
    return devices.value.filter((d) => [d.device_uid, d.name, d.network?.public_ip].some((v) => v && String(v).toLowerCase().includes(term)));
});
const poolList = computed(() => (form.pool_scope === 'SELECTED' ? form.device_ids : form.excluded_device_ids));
const fixedChoices = computed(() => {
    // Keep the current device in the list while editing, even if it is offline now.
    const list = [...eligible.value];
    const current = original.value?.fixed_device;
    if (current && !list.some((d) => d.id === current.id)) list.unshift({ ...current, unavailable: true });
    return list;
});
const eligibleInPool = computed(() => {
    const pool = eligible.value.filter((d) => d.pool_enabled);
    if (form.pool_scope === 'SELECTED') return pool.filter((d) => form.device_ids.includes(d.id)).length;
    return pool.filter((d) => !form.excluded_device_ids.includes(d.id)).length;
});

function togglePoolDevice(id) {
    const list = poolList.value;
    const i = list.indexOf(id);
    i === -1 ? list.push(id) : list.splice(i, 1);
}

const dataBytes = computed(() => {
    if (form.data === 'custom') return Math.round(Number(form.data_amount) * form.data_unit) || null;
    return form.data;
});
// While editing, the package can only grow past what was already used.
const usedBytes = computed(() => original.value?.usage.total_bytes ?? 0);
const presetTooSmall = (b) => isEdit.value && b <= usedBytes.value;

watch(
    () => form.selection_mode,
    () => (errors.value = {}),
);

// ---- Submit ------------------------------------------------------------------
const lines = (text) => text.split(/[\n,]+/).map((v) => v.trim()).filter(Boolean);
const intOrNull = (v) => (v === '' || v === null ? null : Number(v));

function payload() {
    const body = {
        description: form.description.trim() || null,
        client_id: intOrNull(form.client_id),
        selection_mode: form.selection_mode,
        max_concurrent_sessions: intOrNull(form.max_concurrent_sessions),
        destination_policy: {
            allowed_ports: form.ports.trim() ? lines(form.ports).map(Number) : null,
            allowed_hosts: lines(form.allowed_hosts),
            blocked_hosts: lines(form.blocked_hosts),
        },
    };

    if (isFixed.value) {
        body.fixed_device_id = intOrNull(form.fixed_device_id);
        body.offline_policy = form.offline_policy;
    } else {
        body.pool_scope = form.pool_scope;
        body.rotation_mode = form.rotation_mode;
        body.sticky_session_seconds = form.rotation_mode === 'STICKY' ? Math.round(Number(form.sticky_minutes) * 60) : null;
        body.max_sessions_per_device = intOrNull(form.max_sessions_per_device);
        if (form.pool_scope === 'SELECTED') body.device_ids = form.device_ids;
        else body.excluded_device_ids = form.excluded_device_ids;
    }

    // On edit the package is sent only when it changed.
    if (!original.value || dataBytes.value !== original.value.limits.max_total_bytes) body.max_total_bytes = dataBytes.value;

    if (!isEdit.value) {
        body.status = form.status;
        body.password_length = Number(form.password_length);
        body.password_symbols = form.password_symbols;
    }
    return body;
}

async function submit() {
    saving.value = true;
    errors.value = {};
    try {
        if (isEdit.value) {
            await api(`/proxy-accounts/${props.id}`, { method: 'PATCH', body: payload() });
            toast.success('Account updated. The gateway applies the change on the next sessions.');
            router.push({ name: 'proxy-account', params: { id: props.id } });
        } else {
            const r = await api('/proxy-accounts', { method: 'POST', body: payload() });
            issued.value = { credentials: r.credentials, account: r.data };
        }
    } catch (e) {
        errors.value = e.errors ?? {};
        toastError(e);
        if (Object.keys(errors.value).length) requestAnimationFrame(() => document.querySelector('.field-error')?.scrollIntoView({ block: 'center', behavior: 'smooth' }));
    } finally {
        saving.value = false;
    }
}

function closeIssued() {
    const id = issued.value.account.id;
    issued.value = null;
    router.push({ name: 'proxy-account', params: { id } });
}

// First message for a field or any of its children (e.g. destination_policy.allowed_ports.2).
function err(...fields) {
    for (const field of fields) {
        const key = Object.keys(errors.value).find((k) => k === field || k.startsWith(`${field}.`));
        if (key) return errors.value[key][0];
    }
    return null;
}

const chip = (active) =>
    active ? 'border-accent bg-accent text-black' : 'border-line bg-transparent text-slate-600 hover:border-accent hover:text-slate-900';
</script>

<template>
    <div class="mx-auto max-w-4xl space-y-6 pb-24">
        <RouterLink
            :to="isEdit ? { name: 'proxy-account', params: { id } } : { name: 'proxy-accounts' }"
            class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-800"
        >
            <ArrowLeft class="size-4" /> {{ isEdit ? 'Back to the account' : 'Proxy accounts' }}
        </RouterLink>

        <div>
            <h2 class="text-xl font-semibold text-slate-900">
                <template v-if="isEdit">Edit {{ original?.username }}</template>
                <template v-else>Generate proxy · {{ isFixed ? 'specific device' : 'device pool' }}</template>
            </h2>
            <p v-if="!isEdit" class="mt-1 text-sm text-slate-500">
                Username and password are generated automatically. The password is shown only once, at the end. The account does not expire by time:
                it is valid until the data allowance runs out.
            </p>
        </div>

        <p v-if="!ready" class="card p-8 text-center text-sm text-slate-500">Loading devices and settings…</p>

        <form v-if="ready" id="proxy-form" class="space-y-6" @submit.prevent="submit">
            <!-- Identification -->
            <section class="card space-y-4 p-5">
                <h3 class="flex items-center gap-2 font-semibold text-slate-900"><Tag class="size-4 text-slate-400" /> Identification</h3>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="label" for="f-desc">Name or description</label>
                        <input id="f-desc" v-model="form.description" class="input" maxlength="255" placeholder="E.g. Ad verification campaign" />
                        <p v-if="err('description')" class="field-error">{{ err('description') }}</p>
                    </div>
                    <div>
                        <label class="label" for="f-client">Client</label>
                        <select id="f-client" v-model="form.client_id" class="input">
                            <option value="">No client</option>
                            <option v-for="c in clients" :key="c.id" :value="String(c.id)">{{ c.name }}</option>
                        </select>
                        <p v-if="err('client_id')" class="field-error">{{ err('client_id') }}</p>
                    </div>
                </div>
            </section>

            <!-- Data package -->
            <section class="card space-y-4 p-5">
                <h3 class="flex items-center gap-2 font-semibold text-slate-900"><Gauge class="size-4 text-slate-400" /> Data allowance</h3>
                <p class="text-sm text-slate-600">
                    The account does not expire by time. It works until it consumes the allowance (upload + download). When the allowance runs out, the
                    open sessions are terminated immediately and the account becomes inactive for good.
                </p>
                <fieldset>
                    <legend class="label">Data amount</legend>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="b in settings.data_presets_bytes"
                            :key="b"
                            type="button"
                            class="rounded-full border px-3 py-1 text-xs font-medium disabled:cursor-not-allowed disabled:opacity-40"
                            :class="chip(form.data === b)"
                            :aria-pressed="form.data === b"
                            :disabled="presetTooSmall(b)"
                            @click="form.data = b"
                        >
                            {{ bytes(b) }}
                        </button>
                        <button type="button" class="rounded-full border px-3 py-1 text-xs font-medium" :class="chip(form.data === 'custom')" :aria-pressed="form.data === 'custom'" @click="form.data = 'custom'">
                            Other amount
                        </button>
                    </div>
                    <div v-if="form.data === 'custom'" class="mt-3 flex max-w-sm gap-2">
                        <input v-model="form.data_amount" class="input flex-1" type="number" min="0.01" step="any" required aria-label="Data amount" />
                        <select v-model.number="form.data_unit" class="input w-24" aria-label="Unit">
                            <option :value="MB">MB</option>
                            <option :value="GB">GB</option>
                        </select>
                    </div>
                    <p v-if="isEdit" class="mt-2 text-xs text-slate-500">
                        Already used: <span class="font-medium text-slate-700">{{ bytes(usedBytes) }}</span>. The new allowance must be larger than that.
                    </p>
                    <p v-if="err('max_total_bytes')" class="field-error">{{ err('max_total_bytes') }}</p>
                </fieldset>
                <div class="max-w-xs">
                    <label class="label" for="f-concurrent">Account concurrent sessions</label>
                    <input id="f-concurrent" v-model="form.max_concurrent_sessions" class="input" type="number" min="1" max="10000" placeholder="No limit" />
                    <p v-if="err('max_concurrent_sessions')" class="field-error">{{ err('max_concurrent_sessions') }}</p>
                </div>
            </section>

            <!-- Exit device -->
            <section class="card space-y-4 p-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="flex items-center gap-2 font-semibold text-slate-900"><Network class="size-4 text-slate-400" /> Exit device</h3>
                    <div class="inline-flex rounded-lg border border-slate-300 p-0.5" role="radiogroup" aria-label="Selection mode">
                        <button
                            v-for="m in [{ key: 'FIXED', label: 'Specific device', icon: Cpu }, { key: 'RANDOM_POOL', label: 'Random pool', icon: Shuffle }]"
                            :key="m.key"
                            type="button"
                            role="radio"
                            :aria-checked="form.selection_mode === m.key"
                            class="inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition"
                            :class="form.selection_mode === m.key ? 'bg-accent text-black' : 'text-slate-600 hover:text-slate-900'"
                            @click="form.selection_mode = m.key"
                        >
                            <component :is="m.icon" class="size-4" /> {{ m.label }}
                        </button>
                    </div>
                </div>

                <!-- FIXED -->
                <template v-if="isFixed">
                    <p class="text-sm text-slate-500">The account uses only this ESP32. If it becomes unavailable, there is no automatic switch to another device.</p>
                    <div>
                        <label class="label" for="f-device">Online device</label>
                        <select id="f-device" v-model="form.fixed_device_id" class="input">
                            <option value="">Select…</option>
                            <option v-for="d in fixedChoices" :key="d.id" :value="String(d.id)">
                                {{ d.device_uid }}{{ d.name ? ` · ${d.name}` : '' }}{{ d.public_ip ? ` · ${d.public_ip}` : '' }}{{ d.city ? ` · ${d.city}` : '' }}{{
                                    d.unavailable ? ' · unavailable now' : ` · ${d.active_sessions}/${d.max_sessions} sessions`
                                }}
                            </option>
                        </select>
                        <p v-if="err('fixed_device_id')" class="field-error">{{ err('fixed_device_id') }}</p>
                        <p v-else-if="!eligible.length" class="mt-1 text-xs text-slate-500">
                            No device can serve right now. It must be online and authenticated.
                        </p>
                    </div>
                    <fieldset>
                        <legend class="label">If the device becomes unavailable</legend>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <label
                                v-for="(p, key) in OFFLINE_POLICIES"
                                :key="key"
                                class="flex cursor-pointer gap-3 rounded-lg border p-3 text-sm"
                                :class="form.offline_policy === key ? 'border-brand-600 bg-brand-50' : 'border-slate-200 hover:border-slate-300'"
                            >
                                <input v-model="form.offline_policy" type="radio" :value="key" class="mt-0.5" />
                                <span>
                                    <span class="font-medium text-slate-900">{{ p.label }}</span>
                                    <span class="mt-0.5 block text-xs text-slate-500">{{ p.hint }}</span>
                                </span>
                            </label>
                        </div>
                    </fieldset>
                </template>

                <!-- POOL -->
                <template v-else>
                    <p class="text-sm text-slate-500">
                        The VPS picks an eligible ESP32 for each new session. An open session stays on the same device until it ends.
                        <span class="font-medium text-slate-700">{{ eligibleInPool }} eligible device(s) now.</span>
                    </p>
                    <fieldset>
                        <legend class="label">Devices</legend>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="rounded-full border px-3 py-1 text-xs font-medium" :class="chip(form.pool_scope === 'ALL')" :aria-pressed="form.pool_scope === 'ALL'" @click="form.pool_scope = 'ALL'">
                                All eligible
                            </button>
                            <button type="button" class="rounded-full border px-3 py-1 text-xs font-medium" :class="chip(form.pool_scope === 'SELECTED')" :aria-pressed="form.pool_scope === 'SELECTED'" @click="form.pool_scope = 'SELECTED'">
                                Only the selected
                            </button>
                        </div>
                        <p class="mt-2 text-xs text-slate-500">
                            {{ form.pool_scope === 'ALL' ? 'Check the devices this account must not use.' : 'Check the devices this account can use.' }}
                            Only those online, in the pool and with capacity enter the draw.
                        </p>
                        <div class="mt-2 rounded-lg border border-slate-200">
                            <div class="relative border-b border-slate-200">
                                <Search class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                                <input v-model="deviceFilter" class="w-full rounded-t-lg py-2 pr-3 pl-9 text-sm outline-none" type="search" placeholder="Filter devices" aria-label="Filter devices" />
                            </div>
                            <ul class="max-h-64 divide-y divide-line overflow-y-auto">
                                <li v-for="d in filteredDevices" :key="d.id">
                                    <label class="flex cursor-pointer items-center gap-3 px-3 py-2 text-sm hover:bg-elevated">
                                        <input type="checkbox" :checked="poolList.includes(d.id)" @change="togglePoolDevice(d.id)" />
                                        <span class="font-mono text-xs text-slate-900">{{ d.device_uid }}</span>
                                        <span class="truncate text-slate-500">{{ d.name }}</span>
                                        <span v-if="!d.service?.pool_enabled" class="text-xs text-slate-400">out of pool</span>
                                        <StatusBadge class="ml-auto" :value="d.status" :map="DEVICE_STATUS" />
                                    </label>
                                </li>
                                <li v-if="!filteredDevices.length" class="px-3 py-4 text-center text-sm text-slate-500">No devices.</li>
                            </ul>
                        </div>
                        <p v-if="err('device_ids', 'excluded_device_ids')" class="field-error">{{ err('device_ids', 'excluded_device_ids') }}</p>
                    </fieldset>

                    <fieldset>
                        <legend class="label">Rotation between sessions</legend>
                        <div class="grid gap-2 sm:grid-cols-3">
                            <label
                                v-for="(r, key) in ROTATION_MODES"
                                :key="key"
                                class="flex cursor-pointer gap-3 rounded-lg border p-3 text-sm"
                                :class="form.rotation_mode === key ? 'border-brand-600 bg-brand-50' : 'border-slate-200 hover:border-slate-300'"
                            >
                                <input v-model="form.rotation_mode" type="radio" :value="key" class="mt-0.5" />
                                <span>
                                    <span class="font-medium text-slate-900">{{ r.label }}</span>
                                    <span class="mt-0.5 block text-xs text-slate-500">{{ r.hint }}</span>
                                </span>
                            </label>
                        </div>
                    </fieldset>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div v-if="form.rotation_mode === 'STICKY'">
                            <label class="label" for="f-sticky">Keep the device for (minutes)</label>
                            <input id="f-sticky" v-model="form.sticky_minutes" class="input" type="number" min="1" max="1440" required />
                            <p v-if="err('sticky_session_seconds')" class="field-error">{{ err('sticky_session_seconds') }}</p>
                        </div>
                        <div>
                            <label class="label" for="f-perdev">Maximum concurrent sessions per device</label>
                            <input id="f-perdev" v-model="form.max_sessions_per_device" class="input" type="number" min="1" max="1000" placeholder="Device capacity" />
                            <p v-if="err('max_sessions_per_device')" class="field-error">{{ err('max_sessions_per_device') }}</p>
                        </div>
                    </div>
                </template>
            </section>

            <!-- Destinations -->
            <section class="card space-y-4 p-5">
                <h3 class="flex items-center gap-2 font-semibold text-slate-900"><Globe class="size-4 text-slate-400" /> Destination restrictions</h3>
                <p class="flex gap-2 rounded-md border border-line bg-elevated px-3 py-2 text-xs text-slate-600">
                    <Info class="mt-0.5 size-3.5 shrink-0 text-slate-400" />
                    Always blocked, for any account: the home's local network and other private ranges, and the email ports
                    ({{ settings.blocked_ports.join(', ') }}).
                </p>
                <div>
                    <label class="label" for="f-ports">Allowed ports</label>
                    <input id="f-ports" v-model="form.ports" class="input" :placeholder="`Default: ${settings.default_ports.join(', ')}`" />
                    <p v-if="err('destination_policy.allowed_ports')" class="field-error">{{ err('destination_policy.allowed_ports') }}</p>
                    <p v-else class="mt-1 text-xs text-slate-500">Separate with commas. Empty uses the default.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label class="label" for="f-allowed">Only these destinations</label>
                        <textarea id="f-allowed" v-model="form.allowed_hosts" class="input font-mono text-xs" rows="4" placeholder="example.com&#10;*.example.org" />
                        <p v-if="err('destination_policy.allowed_hosts')" class="field-error">{{ err('destination_policy.allowed_hosts') }}</p>
                        <p v-else class="mt-1 text-xs text-slate-500">One per line. Empty allows any public destination.</p>
                    </div>
                    <div>
                        <label class="label" for="f-blocked">Blocked destinations</label>
                        <textarea id="f-blocked" v-model="form.blocked_hosts" class="input font-mono text-xs" rows="4" placeholder="*.blocked-example.com" />
                        <p v-if="err('destination_policy.blocked_hosts')" class="field-error">{{ err('destination_policy.blocked_hosts') }}</p>
                        <p v-else class="mt-1 text-xs text-slate-500">Domains (accepts *.domain) or IPs.</p>
                    </div>
                </div>
            </section>

            <!-- Credential -->
            <section v-if="!isEdit" class="card space-y-4 p-5">
                <h3 class="flex items-center gap-2 font-semibold text-slate-900"><KeyRound class="size-4 text-slate-400" /> Credential</h3>
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <label class="label" for="f-plen">Password length</label>
                        <input id="f-plen" v-model="form.password_length" class="input" type="number" :min="settings.password.min_length" :max="settings.password.max_length" />
                        <p v-if="err('password_length')" class="field-error">{{ err('password_length') }}</p>
                    </div>
                    <div class="flex items-end pb-2">
                        <label class="flex items-center gap-2 text-sm text-slate-700">
                            <input v-model="form.password_symbols" type="checkbox" /> Include symbols (<span class="font-mono">{{ settings.password.symbols }}</span>)
                        </label>
                    </div>
                    <div>
                        <label class="label" for="f-status">Initial status</label>
                        <select id="f-status" v-model="form.status" class="input">
                            <option value="ACTIVE">Active</option>
                            <option value="SUSPENDED">Suspended</option>
                        </select>
                    </div>
                </div>
                <p class="text-xs text-slate-500">
                    Random password generated on the server and stored with bcrypt. The offered symbols do not need escaping in the proxy URL.
                </p>
            </section>
        </form>

        <!-- Sticky actions -->
        <div v-if="ready" class="fixed inset-x-0 bottom-0 z-30 border-t border-line bg-black/90 backdrop-blur lg:left-64">
            <div class="mx-auto flex max-w-4xl items-center justify-end gap-2 px-4 py-3 sm:px-6">
                <RouterLink :to="isEdit ? { name: 'proxy-account', params: { id } } : { name: 'proxy-accounts' }" class="btn-secondary">Cancel</RouterLink>
                <button class="btn-primary" form="proxy-form" type="submit" :disabled="saving">
                    {{ isEdit ? 'Save changes' : 'Generate proxy account' }}
                </button>
            </div>
        </div>

        <CredentialsModal
            v-if="issued"
            :credentials="issued.credentials"
            :account="issued.account"
            :gateway="settings?.gateway"
            title="Proxy account generated"
            @close="closeIssued"
        />
    </div>
</template>
