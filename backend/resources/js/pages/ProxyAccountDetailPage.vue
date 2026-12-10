<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
    AlertTriangle,
    ArrowLeft,
    BarChart3,
    Ban,
    Cpu,
    FileClock,
    Gauge,
    Globe,
    KeyRound,
    Network,
    Pause,
    Pencil,
    Play,
    Shuffle,
    Trash2,
    Unplug,
    UserRound,
} from 'lucide-vue-next';
import { api, ApiError } from '@/lib/api';
import { canWrite } from '@/lib/auth';
import { now, usePolling } from '@/lib/live';
import { bytes, dateTime, duration, minutesLabel, number, relative } from '@/lib/format';
import {
    DEVICE_STATUS,
    OFFLINE_POLICIES,
    PROTOCOLS,
    PROXY_AUDIT_LABELS,
    PROXY_FINAL_STATUSES,
    PROXY_STATUS,
    ROTATION_MODES,
    SELECTION_MODES,
    SESSION_STATUS,
    describeAudit,
} from '@/lib/status';
import { toast, toastError } from '@/lib/toast';
import StatusBadge from '@/components/StatusBadge.vue';
import DetailList from '@/components/DetailList.vue';
import CopyButton from '@/components/CopyButton.vue';
import Modal from '@/components/Modal.vue';
import Pagination from '@/components/Pagination.vue';
import EmptyState from '@/components/EmptyState.vue';
import UsageMeter from '@/components/UsageMeter.vue';
import CredentialsModal from '@/components/CredentialsModal.vue';

const props = defineProps({ id: { type: String, required: true } });
const router = useRouter();

const account = ref(null);
const notFound = ref(false);
const settings = ref(null);
const tab = ref('sessions');
const sessions = ref({ data: [], meta: null, page: 1 });
const usage = ref(null);
const audit = ref({ data: [], meta: null, page: 1 });

async function loadAccount() {
    try {
        account.value = (await api(`/proxy-accounts/${props.id}`)).data;
    } catch (e) {
        if (e instanceof ApiError && e.status === 404) notFound.value = true;
        else throw e;
    }
}

async function loadTab() {
    if (tab.value === 'sessions') {
        const r = await api(`/proxy-accounts/${props.id}/sessions`, { query: { page: sessions.value.page, per_page: 15 } });
        sessions.value = { ...sessions.value, data: r.data, meta: r.meta };
    } else if (tab.value === 'usage') {
        usage.value = (await api(`/proxy-accounts/${props.id}/usage`)).data;
    } else {
        const r = await api(`/proxy-accounts/${props.id}/audit`, { query: { page: audit.value.page, per_page: 15 } });
        audit.value = { ...audit.value, data: r.data, meta: r.meta };
    }
}

const { refresh } = usePolling(async () => {
    await loadAccount();
    if (!notFound.value) await loadTab();
}, 5000);
watch(tab, () => loadTab().catch(() => {}));
onMounted(async () => {
    settings.value = (await api('/proxy/settings').catch(() => ({ data: null }))).data;
});

const a = computed(() => account.value);
// Used up (LIMIT_REACHED) or cancelled: no action brings the account back.
const final = computed(() => PROXY_FINAL_STATUSES.includes(a.value?.status));

const statusNote = computed(() => {
    const acc = a.value;
    if (!acc) return null;
    if (acc.status === 'SUSPENDED' && acc.suspension_source === 'DEVICE') return 'Suspended automatically: the fixed device is unavailable. It becomes active again when the device returns.';
    if (acc.status === 'SUSPENDED') return `Suspended by the operator${acc.status_reason ? `: ${acc.status_reason}` : '.'}`;
    if (acc.status === 'LIMIT_REACHED') {
        return `The ${bytes(acc.limits.max_total_bytes)} data allowance ran out on ${dateTime(acc.status_changed_at)}. The sessions were terminated and the account can no longer be used. Generate a new account to continue.`;
    }
    if (acc.status === 'REVOKED') return `Revoked on ${dateTime(acc.revoked_at)}${acc.status_reason ? `: ${acc.status_reason}` : ''}. The credential will not work again.`;
    return null;
});

// FIXED + REJECT: still ACTIVE, but nothing gets through while the device is down.
const deviceWarning = computed(() => {
    const acc = a.value;
    if (!acc || acc.selection_mode !== 'FIXED' || acc.status !== 'ACTIVE') return null;
    const dev = acc.fixed_device;
    if (!dev || dev.deleted) return 'The fixed device was removed. Edit the account and choose another.';
    if (dev.status !== 'ONLINE') return `The fixed device is ${DEVICE_STATUS[dev.status]?.label.toLowerCase() ?? dev.status}: new connections are refused until it returns.`;
    return null;
});

const exitItems = computed(() => {
    const acc = a.value;
    if (acc.selection_mode === 'FIXED') {
        return [
            { label: 'Mode', value: SELECTION_MODES.FIXED.label },
            { key: 'device', label: 'Device', value: acc.fixed_device },
            { label: 'Exit IP', value: acc.fixed_device?.public_ip, mono: true, hint: 'Residential IP observed by the VPS' },
            { label: 'If it becomes unavailable', value: OFFLINE_POLICIES[acc.offline_policy]?.label },
        ];
    }
    const pool = acc.pool;
    return [
        { label: 'Mode', value: SELECTION_MODES.RANDOM_POOL.label },
        {
            key: 'pool',
            label: 'Devices',
            value: pool.scope === 'SELECTED' ? pool.devices : pool.excluded_devices,
        },
        { label: 'Rotation', value: ROTATION_MODES[pool.rotation_mode]?.label },
        { label: 'Sticky session', value: pool.sticky_session_seconds ? minutesLabel(Math.round(pool.sticky_session_seconds / 60)) : null },
        { label: 'Sessions per device', value: pool.max_sessions_per_device ?? 'Device capacity' },
    ];
});

const packageItems = computed(() => {
    const l = a.value.limits;
    const u = a.value.usage;
    return [
        { label: 'Remaining', value: a.value.status === 'LIMIT_REACHED' ? 'Exhausted' : bytes(u.remaining_bytes) },
        { label: 'Concurrent sessions', value: l.max_concurrent_sessions ?? 'No limit' },
        { label: 'When the allowance runs out', value: 'Terminates the sessions and permanently deactivates the account' },
    ];
});

const destinationItems = computed(() => {
    const p = a.value.destination_policy;
    return [
        { label: 'Ports', value: (p.allowed_ports ?? p.default_ports).join(', ') + (p.allowed_ports ? '' : ' (default)'), mono: true },
        { label: 'Only these destinations', value: p.allowed_hosts.length ? p.allowed_hosts.join(', ') : 'Any public destination', mono: p.allowed_hosts.length > 0 },
        { label: 'Blocked', value: p.blocked_hosts.length ? p.blocked_hosts.join(', ') : '—', mono: p.blocked_hosts.length > 0 },
    ];
});

const usageItems = computed(() => {
    const u = a.value.usage;
    return [
        { label: 'Download (received)', value: bytes(u.download_bytes) },
        { label: 'Upload (sent)', value: bytes(u.upload_bytes) },
        { label: 'Connected time', value: duration(u.seconds) },
        { label: 'Active sessions', value: number(u.active_sessions ?? 0) },
        { label: 'Last used', value: u.last_used_at ? relative(u.last_used_at, now.value) : 'Never used' },
    ];
});

// ---- Actions -----------------------------------------------------------------
const busy = ref(false);
const confirm = ref(null);
const rotating = ref(null);
const issued = ref(null);

async function run(path, body, message) {
    busy.value = true;
    try {
        const r = await api(`/proxy-accounts/${props.id}/${path}`, { method: 'POST', body });
        if (r?.data?.id) account.value = r.data;
        toast.success(message);
        confirm.value = null;
        refresh();
        return r;
    } catch (e) {
        toastError(e);
        return null;
    } finally {
        busy.value = false;
    }
}

function askSuspend() {
    confirm.value = {
        title: 'Suspend account',
        text: 'New connections start being refused at the gateway until the account is reactivated.',
        label: 'Suspend',
        reason: '',
        terminate: false,
        action: () => run('suspend', { reason: confirm.value.reason || null, terminate_sessions: confirm.value.terminate }, 'Account suspended.'),
    };
}

function askRevoke() {
    confirm.value = {
        title: 'Revoke account',
        text: 'The credential is revoked permanently: the gateway refuses new logins and terminates all of this account\'s sessions. This cannot be undone.',
        label: 'Revoke account',
        danger: true,
        reason: '',
        action: () => run('revoke', { reason: confirm.value.reason || null }, 'Account revoked.'),
    };
}

function askTerminate() {
    confirm.value = {
        title: 'Terminate sessions',
        text: `The gateway closes this account's ${a.value.usage.active_sessions ?? 0} active session(s). The account stays ${PROXY_STATUS[a.value.status].label.toLowerCase()}.`,
        label: 'Terminate sessions',
        danger: true,
        action: () => run('sessions/terminate', undefined, 'Termination sent to the gateway.'),
    };
}

function askTerminateOne(session) {
    confirm.value = {
        title: 'Terminate session',
        text: `Close the session to ${session.destination}?`,
        label: 'Terminate',
        danger: true,
        action: async () => {
            busy.value = true;
            try {
                await api(`/proxy-sessions/${session.id}/terminate`, { method: 'POST' });
                toast.success('Termination sent to the gateway.');
                confirm.value = null;
            } catch (e) {
                toastError(e);
            } finally {
                busy.value = false;
            }
        },
    };
}

function askDelete() {
    confirm.value = {
        title: 'Delete account',
        text: 'The account is revoked (if not already) and leaves the lists. The session history and audit are kept.',
        label: 'Delete',
        danger: true,
        action: async () => {
            busy.value = true;
            try {
                await api(`/proxy-accounts/${props.id}`, { method: 'DELETE' });
                toast.success('Account deleted.');
                router.push({ name: 'proxy-accounts' });
            } catch (e) {
                toastError(e);
            } finally {
                busy.value = false;
            }
        },
    };
}

function openRotate() {
    rotating.value = {
        keep_username: false,
        password_length: settings.value?.password.default_length ?? 24,
        password_symbols: false,
        terminate_sessions: true,
    };
}

async function rotate() {
    const r = await run('credentials/rotate', { ...rotating.value, password_length: Number(rotating.value.password_length) }, 'New credentials generated.');
    if (r) {
        rotating.value = null;
        issued.value = { credentials: r.credentials, account: r.data };
    }
}

</script>

<template>
    <div class="mx-auto max-w-7xl space-y-6">
        <RouterLink :to="{ name: 'proxy-accounts' }" class="inline-flex items-center gap-1.5 text-sm text-slate-500 hover:text-slate-800">
            <ArrowLeft class="size-4" /> Proxy accounts
        </RouterLink>

        <EmptyState v-if="notFound" :icon="UserRound" title="Account not found" text="It may have been deleted." />

        <template v-else-if="a">
            <!-- Header -->
            <section class="card p-5">
                <div class="flex flex-wrap items-start gap-4">
                    <span class="grid size-12 shrink-0 place-items-center rounded-md border border-line bg-elevated text-accent">
                        <component :is="a.selection_mode === 'FIXED' ? Cpu : Shuffle" class="size-6" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-3">
                            <h2 class="truncate font-mono text-xl font-semibold text-slate-900">{{ a.username }}</h2>
                            <CopyButton :text="a.username" label="username" />
                            <StatusBadge :value="a.status" :map="PROXY_STATUS" size="lg" />
                        </div>
                        <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-500">
                            <span v-if="a.description" class="text-slate-700">{{ a.description }}</span>
                            <RouterLink v-if="a.client" :to="{ name: 'proxy-accounts', query: { client_id: a.client.id } }" class="hover:underline">
                                Client: {{ a.client.name }}
                            </RouterLink>
                            <span>{{ SELECTION_MODES[a.selection_mode].label }}</span>
                            <span>Created {{ relative(a.created_at, now) }}{{ a.created_by ? ` by ${a.created_by}` : '' }}</span>
                        </div>
                    </div>
                </div>
                <div v-if="canWrite()" class="mt-4 flex flex-wrap gap-2 border-t border-line pt-4">
                    <template v-if="!final">
                        <RouterLink class="btn-secondary" :to="{ name: 'proxy-account-edit', params: { id } }"><Pencil class="size-4" /> Edit</RouterLink>
                        <button v-if="a.status === 'SUSPENDED'" class="btn-secondary" :disabled="busy" @click="run('reactivate', undefined, 'Account reactivated.')">
                            <Play class="size-4" /> Reactivate
                        </button>
                        <button v-else class="btn-secondary" :disabled="busy" @click="askSuspend"><Pause class="size-4" /> Suspend</button>
                        <button class="btn-secondary" :disabled="busy" @click="openRotate"><KeyRound class="size-4" /> New credentials</button>
                        <button class="btn-secondary" :disabled="busy" @click="askTerminate"><Unplug class="size-4" /> Terminate sessions</button>
                        <button class="btn-secondary text-red-700" :disabled="busy" @click="askRevoke"><Ban class="size-4" /> Revoke</button>
                    </template>
                    <button class="btn-ghost ml-auto text-red-600 hover:bg-red-50 hover:text-red-700" :disabled="busy" @click="askDelete">
                        <Trash2 class="size-4" /> Delete
                    </button>
                </div>
                <p v-if="statusNote" class="mt-4 rounded-md border border-line bg-elevated px-3 py-2 text-sm text-slate-700">{{ statusNote }}</p>
                <p v-if="deviceWarning" class="mt-4 flex gap-2 rounded-md border border-accent/40 bg-accent-dim px-3 py-2 text-sm text-slate-800">
                    <AlertTriangle class="mt-0.5 size-4 shrink-0" style="color: #fcbb00" /> {{ deviceWarning }}
                </p>
            </section>

            <!-- Details -->
            <section class="grid gap-4 md:grid-cols-2">
                <div class="card space-y-4 p-5">
                    <h3 class="flex items-center gap-2 font-semibold text-slate-900"><BarChart3 class="size-4 text-slate-400" /> Usage</h3>
                    <UsageMeter label="Allowance used (upload + download)" :used="a.usage.total_bytes" :limit="a.limits.max_total_bytes" :format="bytes" />
                    <DetailList :items="usageItems" />
                    <p class="text-xs text-slate-500">Measured at the VPS gateway. 1 KB = 1,024 bytes.</p>
                </div>

                <div class="space-y-4">
                    <div class="card p-5">
                        <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Network class="size-4 text-slate-400" /> Exit</h3>
                        <DetailList :items="exitItems">
                            <template #item-device="{ item }">
                                <template v-if="item.value">
                                    <RouterLink :to="{ name: 'device', params: { id: item.value.id } }" class="font-mono text-[13px] hover:underline">{{ item.value.device_uid }}</RouterLink>
                                    <StatusBadge class="ml-2" :value="item.value.status" :map="DEVICE_STATUS" />
                                    <span v-if="item.value.deleted" class="ml-2 text-xs text-slate-500">removed</span>
                                </template>
                                <template v-else>—</template>
                            </template>
                            <template #item-pool="{ item }">
                                <template v-if="a.pool.scope === 'ALL'">
                                    All eligible
                                    <p v-if="item.value?.length" class="mt-1 text-xs text-slate-500">
                                        Except: <span class="font-mono">{{ item.value.map((d) => d.device_uid).join(', ') }}</span>
                                    </p>
                                </template>
                                <ul v-else class="space-y-1">
                                    <li v-for="d in item.value" :key="d.id" class="flex items-center gap-2">
                                        <RouterLink :to="{ name: 'device', params: { id: d.id } }" class="font-mono text-[13px] hover:underline">{{ d.device_uid }}</RouterLink>
                                        <StatusBadge :value="d.status" :map="DEVICE_STATUS" />
                                    </li>
                                </ul>
                            </template>
                        </DetailList>
                    </div>
                    <div class="card p-5">
                        <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Gauge class="size-4 text-slate-400" /> Data allowance</h3>
                        <DetailList :items="packageItems" />
                    </div>
                    <div class="card p-5">
                        <h3 class="mb-2 flex items-center gap-2 font-semibold text-slate-900"><Globe class="size-4 text-slate-400" /> Destinations</h3>
                        <DetailList :items="destinationItems" />
                    </div>
                </div>
            </section>

            <!-- History -->
            <section class="card overflow-hidden">
                <div class="flex gap-1 border-b border-slate-200 px-3" role="tablist">
                    <button
                        v-for="t in [
                            { key: 'sessions', label: 'Sessions' },
                            { key: 'usage', label: 'Usage by device' },
                            { key: 'audit', label: 'Audit' },
                        ]"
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

                <template v-if="tab === 'sessions'">
                    <div v-if="sessions.data.length" class="overflow-x-auto">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Status</th>
                                    <th>Protocol</th>
                                    <th>Device</th>
                                    <th>Exit IP</th>
                                    <th>Destination</th>
                                    <th>Start</th>
                                    <th class="text-right">Duration</th>
                                    <th class="text-right">Upload</th>
                                    <th class="text-right">Download</th>
                                    <th v-if="canWrite()" />
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="s in sessions.data" :key="s.id">
                                    <td><StatusBadge :value="s.status" :map="SESSION_STATUS" /></td>
                                    <td class="text-xs">{{ PROTOCOLS[s.protocol]?.label ?? s.protocol }}</td>
                                    <td class="font-mono text-xs">{{ s.device?.device_uid ?? '—' }}</td>
                                    <td class="font-mono text-xs">{{ s.exit_ip ?? '—' }}</td>
                                    <td class="font-mono text-xs">{{ s.destination }}</td>
                                    <td class="whitespace-nowrap" :title="dateTime(s.started_at)">{{ relative(s.started_at, now) }}</td>
                                    <td class="num text-right">
                                        {{ s.status === 'ACTIVE' ? duration((now - new Date(s.started_at).getTime()) / 1000) : duration(s.duration_seconds) }}
                                    </td>
                                    <td class="num text-right">{{ bytes(s.upload_bytes) }}</td>
                                    <td class="num text-right">{{ bytes(s.download_bytes) }}</td>
                                    <td v-if="canWrite()" class="text-right">
                                        <button v-if="s.status === 'ACTIVE'" class="btn-ghost btn-sm" :disabled="busy" @click="askTerminateOne(s)">Terminate</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <EmptyState v-else :icon="Unplug" title="No sessions" text="Sessions appear here when a client passes traffic through this account." />
                    <Pagination :meta="sessions.meta" @page="(p) => ((sessions.page = p), loadTab())" />
                </template>

                <template v-else-if="tab === 'usage'">
                    <div v-if="usage?.by_device.length" class="overflow-x-auto">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Device</th>
                                    <th class="text-right">Sessions</th>
                                    <th class="text-right">Time</th>
                                    <th class="text-right">Upload</th>
                                    <th class="text-right">Download</th>
                                    <th class="text-right">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in usage.by_device" :key="row.device.id">
                                    <td>
                                        <RouterLink :to="{ name: 'device', params: { id: row.device.id } }" class="font-mono text-xs hover:underline">{{ row.device.device_uid }}</RouterLink>
                                        <span v-if="row.device.name" class="ml-2 text-slate-500">{{ row.device.name }}</span>
                                    </td>
                                    <td class="num text-right">{{ number(row.sessions) }}</td>
                                    <td class="num text-right">{{ duration(row.seconds) }}</td>
                                    <td class="num text-right">{{ bytes(row.upload_bytes) }}</td>
                                    <td class="num text-right">{{ bytes(row.download_bytes) }}</td>
                                    <td class="num text-right font-medium">{{ bytes(row.total_bytes) }}</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr class="border-t border-slate-200 font-medium">
                                    <td class="px-4 py-2">Total · {{ usage.totals.devices }} device(s)</td>
                                    <td class="num px-4 py-2 text-right">{{ number(usage.totals.sessions) }}</td>
                                    <td class="num px-4 py-2 text-right">{{ duration(usage.totals.seconds) }}</td>
                                    <td class="num px-4 py-2 text-right">{{ bytes(usage.totals.upload_bytes) }}</td>
                                    <td class="num px-4 py-2 text-right">{{ bytes(usage.totals.download_bytes) }}</td>
                                    <td class="num px-4 py-2 text-right">{{ bytes(usage.totals.total_bytes) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <EmptyState v-else :icon="BarChart3" title="No usage recorded" text="Usage by device appears here when the account passes traffic." />
                </template>

                <template v-else>
                    <div v-if="audit.data.length" class="overflow-x-auto">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Action</th>
                                    <th>Details</th>
                                    <th>By</th>
                                    <th>IP</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="entry in audit.data" :key="entry.id">
                                    <td class="whitespace-nowrap" :title="dateTime(entry.created_at)">{{ dateTime(entry.created_at) }}</td>
                                    <td class="font-medium text-slate-900">{{ PROXY_AUDIT_LABELS[entry.action] ?? entry.action }}</td>
                                    <td class="text-slate-600">{{ describeAudit(entry) || '—' }}</td>
                                    <td>{{ entry.performed_by ?? 'System' }}</td>
                                    <td class="font-mono text-xs">{{ entry.ip_address ?? '—' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <EmptyState v-else :icon="FileClock" title="No records" />
                    <Pagination :meta="audit.meta" @page="(p) => ((audit.page = p), loadTab())" />
                </template>
            </section>
        </template>

        <!-- Confirmation -->
        <Modal v-if="confirm" :title="confirm.title" @close="confirm = null">
            <p class="text-sm text-slate-600">{{ confirm.text }}</p>
            <div v-if="confirm.reason !== undefined" class="mt-4">
                <label class="label" for="reason">Reason (optional)</label>
                <input id="reason" v-model="confirm.reason" class="input" maxlength="255" />
            </div>
            <label v-if="confirm.terminate !== undefined" class="mt-3 flex items-center gap-2 text-sm text-slate-700">
                <input v-model="confirm.terminate" type="checkbox" /> Also terminate the open sessions
            </label>
            <template #footer>
                <button class="btn-secondary" @click="confirm = null">Back</button>
                <button :class="confirm.danger ? 'btn-danger' : 'btn-primary'" :disabled="busy" @click="confirm.action()">{{ confirm.label }}</button>
            </template>
        </Modal>

        <!-- Rotate credentials -->
        <Modal v-if="rotating" title="Generate new credentials" @close="rotating = null">
            <p class="text-sm text-slate-600">The current password stops working immediately. The new one is shown only once.</p>
            <div class="mt-4 space-y-3">
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input v-model="rotating.keep_username" type="checkbox" /> Keep the username <span class="font-mono">{{ a.username }}</span> (change only the password)
                </label>
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input v-model="rotating.terminate_sessions" type="checkbox" /> Terminate the open sessions using the old credential
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="label" for="r-len">Password length</label>
                        <input id="r-len" v-model="rotating.password_length" class="input" type="number" :min="settings?.password.min_length ?? 16" :max="settings?.password.max_length ?? 64" />
                    </div>
                    <label class="flex items-end gap-2 pb-2 text-sm text-slate-700">
                        <input v-model="rotating.password_symbols" type="checkbox" /> Include symbols
                    </label>
                </div>
            </div>
            <template #footer>
                <button class="btn-secondary" @click="rotating = null">Back</button>
                <button class="btn-primary" :disabled="busy" @click="rotate">Generate</button>
            </template>
        </Modal>

        <CredentialsModal
            v-if="issued"
            :credentials="issued.credentials"
            :account="issued.account"
            :gateway="settings?.gateway"
            title="New credentials"
            @close="issued = null"
        />
    </div>
</template>
