<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
    ArrowLeft,
    Cpu,
    Globe,
    HeartPulse,
    History,
    KeyRound,
    Lock,
    LockOpen,
    Pencil,
    Server,
    SlidersHorizontal,
    Trash2,
    Wifi,
    Wrench,
} from 'lucide-vue-next';
import { api, ApiError } from '@/lib/api';
import { canWrite } from '@/lib/auth';
import { now, usePolling } from '@/lib/live';
import { bytes, coords, dateTime, duration, number, relative } from '@/lib/format';
import { AUTH_STATE, EVENT_LABELS, describeEvent } from '@/lib/status';
import { toast, toastError } from '@/lib/toast';
import StatusBadge from '@/components/StatusBadge.vue';
import RssiMeter from '@/components/RssiMeter.vue';
import DetailList from '@/components/DetailList.vue';
import CopyButton from '@/components/CopyButton.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import EmptyState from '@/components/EmptyState.vue';

const props = defineProps({ id: { type: String, required: true } });
const router = useRouter();

const device = ref(null);
const notFound = ref(false);
const tab = ref('events');
const events = ref({ data: [], meta: null, page: 1 });
const ipHistory = ref({ data: [], meta: null, page: 1 });

async function loadDevice() {
    try {
        device.value = (await api(`/devices/${props.id}`)).data;
    } catch (e) {
        if (e instanceof ApiError && e.status === 404) notFound.value = true;
        else throw e;
    }
}

async function loadTab() {
    if (tab.value === 'events') {
        const r = await api(`/devices/${props.id}/events`, { query: { page: events.value.page, per_page: 15 } });
        events.value = { ...events.value, data: r.data, meta: r.meta };
    } else {
        const r = await api(`/devices/${props.id}/ip-history`, { query: { page: ipHistory.value.page, per_page: 15 } });
        ipHistory.value = { ...ipHistory.value, data: r.data, meta: r.meta };
    }
}

usePolling(async () => {
    await loadDevice();
    if (!notFound.value) await loadTab();
}, 5000);
watch(tab, () => loadTab().catch(() => {}));

const d = computed(() => device.value);
const title = computed(() => d.value?.name || d.value?.device_uid || 'Device');
const hasLocation = computed(() => d.value?.network.location.latitude != null);

const identityItems = computed(() => [
    { key: 'uid', label: 'Device ID', value: d.value.device_uid, mono: true },
    { label: 'MAC Wi-Fi', value: d.value.hardware.mac_address, mono: true },
    { label: 'Chip', value: d.value.hardware.chip_model ? `${d.value.hardware.chip_model} rev ${d.value.hardware.chip_revision ?? '?'}` : null },
    { label: 'Firmware', value: d.value.hardware.firmware_version },
    { key: 'auth', label: 'Authentication', value: d.value.auth_state },
    { label: 'Auto-enrollment', value: dateTime(d.value.enrolled_at) },
]);

// Tried to enroll again while its credential is still valid (e.g. after a
// factory reset). Revoking the credential lets it back in.
const recentConflict = computed(() =>
    d.value?.auth_state === 'AUTHENTICATED' && events.value.page === 1
        ? events.value.data.find((e) => e.type === 'ENROLL_CONFLICT' && now.value - new Date(e.created_at).getTime() < 30 * 60 * 1000)
        : null,
);

const wifiItems = computed(() => [
    { label: 'SSID', value: d.value.wifi.ssid },
    { label: 'BSSID', value: d.value.wifi.bssid, mono: true },
    { label: 'Channel', value: d.value.wifi.channel },
    { key: 'rssi', label: 'RSSI', value: d.value.wifi.rssi },
    { label: 'Local IP', value: d.value.wifi.local_ip, mono: true },
    { label: 'Gateway', value: d.value.wifi.gateway_ip, mono: true },
    { label: 'Subnet mask', value: d.value.wifi.subnet_mask, mono: true },
]);

const networkItems = computed(() => {
    const loc = d.value.network.location;
    const place = [loc.city, loc.region, loc.country].filter(Boolean).join(', ');
    return [
        { label: 'Public IP', value: d.value.network.public_ip, mono: true },
        { label: 'Approximate location', value: place || null, hint: 'GeoIP from public IP (MaxMind)' },
        { label: 'Coordinates', value: hasLocation.value ? coords(loc.latitude, loc.longitude) : null, mono: true },
        { label: 'Provider (ASN)', value: loc.asn_org },
    ];
});

const systemItems = computed(() => [
    { key: 'uptime', label: 'Uptime', value: duration(d.value.system.uptime_seconds) },
    { label: 'Free heap', value: bytes(d.value.system.free_heap) },
    { label: 'Lowest free heap', value: bytes(d.value.system.min_free_heap), hint: 'Minimum since boot' },
    { label: 'Largest allocatable block', value: bytes(d.value.system.max_alloc_heap) },
    { label: 'Free PSRAM', value: bytes(d.value.system.free_psram) },
    { label: 'CPU', value: d.value.system.cpu_freq_mhz ? `${d.value.system.cpu_freq_mhz} MHz` : null },
    { label: 'Temperature', value: d.value.system.temperature_c != null ? `${number(d.value.system.temperature_c)} °C` : null },
    { label: 'Last reset reason', value: d.value.system.reset_reason },
    { label: 'Last boot', value: dateTime(d.value.last_boot_at) },
]);

const heartbeatItems = computed(() => [
    { key: 'last', label: 'Last heartbeat', value: d.value.heartbeat.last_at },
    { label: 'Interval', value: `${d.value.heartbeat.interval} s` },
    { label: 'Sequence', value: number(d.value.heartbeat.seq) },
    { label: 'Boot ID', value: d.value.heartbeat.boot_id, mono: true },
    { label: 'Status since', value: dateTime(d.value.status_changed_at) },
]);

const serviceItems = computed(() => [
    { label: 'Exit pool', value: d.value.service.pool_enabled ? 'In the pool' : 'Out of the pool' },
    { label: 'Concurrent sessions', value: number(d.value.service.max_sessions) },
    { label: 'Notes', value: d.value.notes },
]);

// ---- Actions -----------------------------------------------------------------
const busy = ref(false);
const confirm = ref(null); // { title, text, action, danger, label, reason? }

async function run(path, body, message) {
    busy.value = true;
    try {
        device.value = (await api(`/devices/${props.id}/${path}`, { method: 'POST', body })).data;
        toast.success(message);
        confirm.value = null;
        await loadTab();
    } catch (e) {
        toastError(e);
    } finally {
        busy.value = false;
    }
}

function askBlock() {
    confirm.value = {
        title: 'Block device',
        text: 'The device leaves the service and the next heartbeat gets a 403. The credential is kept; unblock it whenever you want.',
        label: 'Block',
        danger: true,
        reason: '',
        action: () => run('block', { reason: confirm.value.reason || null }, 'Device blocked.'),
    };
}

function askRevoke() {
    confirm.value = {
        title: 'Revoke credential',
        text: 'The device secret is invalidated. On the next heartbeat the ESP32 gets a 401 and re-enrolls on its own with a new credential. Also use this to let a reset ESP32 back in.',
        label: 'Revoke credential',
        danger: true,
        action: () => run('credentials/revoke', undefined, 'Credential revoked.'),
    };
}

function askDelete() {
    confirm.value = {
        title: 'Remove device',
        text: 'The device leaves the lists and loses its name and settings. If the ESP32 stays on, it re-enrolls and comes back as a new device. To stop it from coming back, block it instead of removing it.',
        label: 'Remove',
        danger: true,
        action: async () => {
            busy.value = true;
            try {
                await api(`/devices/${props.id}`, { method: 'DELETE' });
                toast.success('Device removed.');
                router.push({ name: 'devices' });
            } catch (e) {
                toastError(e);
            } finally {
                busy.value = false;
            }
        },
    };
}

const toggleMaintenance = () =>
    run(
        'maintenance',
        { enabled: d.value.status !== 'MAINTENANCE' },
        d.value.status === 'MAINTENANCE' ? 'Maintenance ended.' : 'Device in maintenance.',
    );

// ---- Edit --------------------------------------------------------------------
const editing = ref(false);
const form = ref({});
const formErrors = ref({});

function openEdit() {
    form.value = {
        name: d.value.name ?? '',
        heartbeat_interval: d.value.heartbeat.interval,
        max_sessions: d.value.service.max_sessions,
        pool_enabled: d.value.service.pool_enabled,
        notes: d.value.notes ?? '',
    };
    formErrors.value = {};
    editing.value = true;
}

async function saveEdit() {
    busy.value = true;
    formErrors.value = {};
    try {
        const body = {
            ...form.value,
            name: form.value.name || null,
            notes: form.value.notes || null,
            heartbeat_interval: Number(form.value.heartbeat_interval),
            max_sessions: Number(form.value.max_sessions),
        };
        device.value = (await api(`/devices/${props.id}`, { method: 'PATCH', body })).data;
        editing.value = false;
        toast.success('Device updated.');
        await loadTab();
    } catch (e) {
        formErrors.value = e.errors ?? {};
        toastError(e);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-6">
        <RouterLink :to="{ name: 'devices' }" class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-800">
            <ArrowLeft class="size-4" /> Devices
        </RouterLink>

        <EmptyState v-if="notFound" :icon="Cpu" title="Device not found" text="It may have been removed." />

        <template v-else-if="d">
            <!-- Header -->
            <section class="card flex flex-wrap items-start gap-4 p-5">
                <span class="grid size-12 shrink-0 place-items-center rounded-md border border-line bg-elevated text-accent">
                    <Cpu class="size-6" />
                </span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-3">
                        <h2 class="truncate text-xl font-semibold text-slate-900">{{ title }}</h2>
                        <StatusBadge :value="d.status" size="lg" />
                    </div>
                    <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500">
                        <span class="inline-flex items-center gap-2 font-mono text-xs">{{ d.device_uid }} <CopyButton :text="d.device_uid" label="UID" /></span>
                        <span :title="dateTime(d.heartbeat.last_at)">Last heartbeat {{ relative(d.heartbeat.last_at, now) }}</span>
                    </div>
                </div>
                <div v-if="canWrite()" class="flex flex-wrap gap-2">
                    <button class="btn-secondary" :disabled="busy" @click="openEdit"><Pencil class="size-4" /> Edit</button>
                    <button v-if="d.status !== 'BLOCKED'" class="btn-secondary" :disabled="busy" @click="toggleMaintenance">
                        <Wrench class="size-4" /> {{ d.status === 'MAINTENANCE' ? 'End maintenance' : 'Maintenance' }}
                    </button>
                    <button v-if="d.status === 'BLOCKED'" class="btn-secondary" :disabled="busy" @click="run('unblock', undefined, 'Device unblocked.')">
                        <LockOpen class="size-4" /> Unblock
                    </button>
                    <button v-else class="btn-secondary" :disabled="busy" @click="askBlock"><Lock class="size-4" /> Block</button>
                    <button class="btn-secondary" :disabled="busy || d.auth_state !== 'AUTHENTICATED'" @click="askRevoke">
                        <KeyRound class="size-4" /> Revoke credential
                    </button>
                    <button class="btn-ghost text-red-600 hover:bg-red-50 hover:text-red-700" :disabled="busy" title="Remove" @click="askDelete">
                        <Trash2 class="size-4" />
                    </button>
                </div>
            </section>

            <!-- Needs attention -->
            <section v-if="recentConflict" class="card flex flex-wrap items-center gap-4 p-4">
                <KeyRound class="size-5 shrink-0 text-slate-400" aria-hidden="true" />
                <p class="min-w-0 flex-1 text-sm text-slate-700">
                    This ESP32 tried to re-enroll {{ relative(recentConflict.created_at, now) }}, but the current credential is still valid. This
                    happens after a factory reset. If this was you, revoke the credential to let it back in.
                </p>
                <button v-if="canWrite()" class="btn-secondary" :disabled="busy" @click="askRevoke"><KeyRound class="size-4" /> Revoke credential</button>
            </section>

            <!-- Details -->
            <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <div class="card p-5">
                    <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Cpu class="size-4 text-slate-400" /> Identification</h3>
                    <DetailList :items="identityItems">
                        <template #item-auth="{ item }"><StatusBadge :value="item.value" :map="AUTH_STATE" /></template>
                    </DetailList>
                </div>
                <div class="card p-5">
                    <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Wifi class="size-4 text-slate-400" /> Wi-Fi</h3>
                    <DetailList :items="wifiItems">
                        <template #item-rssi="{ item }"><RssiMeter :rssi="item.value" /></template>
                    </DetailList>
                </div>
                <div class="card p-5">
                    <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Globe class="size-4 text-slate-400" /> Network & location</h3>
                    <DetailList :items="networkItems" />
                    <p v-if="!d.network.location.country && d.network.public_ip" class="mt-3 rounded-md border border-line bg-elevated px-3 py-2 text-xs text-slate-500">
                        No geolocation: the IP is from a local network (backend on the same LAN) or the GeoLite2 databases are not configured.
                    </p>
                </div>
                <div class="card p-5">
                    <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Server class="size-4 text-slate-400" /> System</h3>
                    <DetailList :items="systemItems" />
                </div>
                <div class="card p-5">
                    <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><HeartPulse class="size-4 text-slate-400" /> Heartbeat</h3>
                    <DetailList :items="heartbeatItems">
                        <template #item-last="{ item }">
                            <span :title="dateTime(item.value)">{{ relative(item.value, now) }}</span>
                            <span class="ml-1 text-xs text-slate-500">({{ dateTime(item.value) }})</span>
                        </template>
                    </DetailList>
                </div>
                <div class="card p-5">
                    <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><SlidersHorizontal class="size-4 text-slate-400" /> Service</h3>
                    <DetailList :items="serviceItems" />
                </div>
            </section>

            <!-- History -->
            <section class="card overflow-hidden">
                <div class="flex gap-1 border-b border-slate-200 px-3" role="tablist">
                    <button
                        v-for="t in [{ key: 'events', label: 'Events' }, { key: 'ip', label: 'Public IP history' }]"
                        :key="t.key"
                        role="tab"
                        :aria-selected="tab === t.key"
                        class="-mb-px border-b-2 px-3 py-3 text-sm font-medium transition"
                        :class="tab === t.key ? 'border-brand-600 text-slate-900' : 'border-transparent text-slate-500 hover:text-slate-800'"
                        @click="tab = t.key"
                    >
                        {{ t.label }}
                    </button>
                </div>

                <template v-if="tab === 'events'">
                    <EmptyState v-if="!events.data.length" :icon="History" title="No events" />
                    <div v-else class="overflow-x-auto">
                        <table class="table">
                            <thead>
                                <tr><th>When</th><th>Event</th><th>Details</th><th>By</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="e in events.data" :key="e.id">
                                    <td class="text-xs whitespace-nowrap" :title="relative(e.created_at, now)">{{ dateTime(e.created_at) }}</td>
                                    <td class="font-medium text-slate-900">{{ EVENT_LABELS[e.type] ?? e.type }}</td>
                                    <td class="text-slate-600">{{ describeEvent(e) || '—' }}</td>
                                    <td class="text-slate-600">{{ e.performed_by?.name ?? 'System' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <Pagination :meta="events.meta" @page="(p) => ((events.page = p), loadTab())" />
                </template>

                <template v-else>
                    <EmptyState v-if="!ipHistory.data.length" :icon="Globe" title="No IP recorded yet" />
                    <div v-else class="overflow-x-auto">
                        <table class="table">
                            <thead>
                                <tr><th>Public IP</th><th>Location</th><th>Provider</th><th>First seen</th><th>Last seen</th><th>Heartbeats</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="h in ipHistory.data" :key="h.id">
                                    <td class="font-mono text-xs">{{ h.public_ip }}</td>
                                    <td>{{ [h.location.city, h.location.region, h.location.country].filter(Boolean).join(', ') || '—' }}</td>
                                    <td>{{ h.location.asn_org ?? '—' }}</td>
                                    <td class="text-xs whitespace-nowrap">{{ dateTime(h.first_seen_at) }}</td>
                                    <td class="text-xs whitespace-nowrap">{{ dateTime(h.last_seen_at) }}</td>
                                    <td class="num">{{ number(h.heartbeat_count) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <Pagination :meta="ipHistory.meta" @page="(p) => ((ipHistory.page = p), loadTab())" />
                </template>
            </section>
        </template>

        <!-- Confirmation -->
        <Modal v-if="confirm" :title="confirm.title" @close="confirm = null">
            <p class="text-sm text-slate-600">{{ confirm.text }}</p>
            <div v-if="confirm.reason !== undefined" class="mt-4">
                <label class="label" for="reason">Reason (optional)</label>
                <input id="reason" v-model="confirm.reason" class="input" maxlength="255" placeholder="E.g. suspicious behavior" />
            </div>
            <template #footer>
                <button class="btn-secondary" @click="confirm = null">Cancel</button>
                <button :class="confirm.danger ? 'btn-danger' : 'btn-primary'" :disabled="busy" @click="confirm.action()">{{ confirm.label }}</button>
            </template>
        </Modal>

        <!-- Edit -->
        <Modal v-if="editing" title="Edit device" @close="editing = false">
            <form id="edit-device" class="grid grid-cols-2 gap-4" @submit.prevent="saveEdit">
                <div class="col-span-2">
                    <label class="label" for="e-name">Name</label>
                    <input id="e-name" v-model="form.name" class="input" placeholder="E.g. Living room, Silva home" />
                    <p v-if="formErrors.name" class="field-error">{{ formErrors.name[0] }}</p>
                </div>
                <div>
                    <label class="label" for="e-hb">Heartbeat interval (s)</label>
                    <input id="e-hb" v-model="form.heartbeat_interval" class="input" type="number" min="10" max="600" required />
                    <p v-if="formErrors.heartbeat_interval" class="field-error">{{ formErrors.heartbeat_interval[0] }}</p>
                    <p v-else class="mt-1 text-xs text-slate-500">Applied on the next heartbeat.</p>
                </div>
                <div>
                    <label class="label" for="e-ms">Concurrent sessions</label>
                    <input id="e-ms" v-model="form.max_sessions" class="input" type="number" min="1" max="256" required />
                    <p v-if="formErrors.max_sessions" class="field-error">{{ formErrors.max_sessions[0] }}</p>
                </div>
                <label class="col-span-2 flex items-center gap-2 text-sm text-slate-700">
                    <input v-model="form.pool_enabled" type="checkbox" class="size-4 rounded border-slate-300" />
                    In the exit pool (random selection)
                </label>
                <div class="col-span-2">
                    <label class="label" for="e-notes">Notes</label>
                    <textarea id="e-notes" v-model="form.notes" class="input" rows="3" />
                </div>
            </form>
            <template #footer>
                <button class="btn-secondary" @click="editing = false">Cancel</button>
                <button class="btn-primary" form="edit-device" type="submit" :disabled="busy">Save</button>
            </template>
        </Modal>
    </div>
</template>
