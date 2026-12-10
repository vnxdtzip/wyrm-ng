<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Activity, ArrowDownToLine, ArrowUpFromLine, Cpu, Gauge, PlugZap, Search, UserRound, X } from 'lucide-vue-next';
import { api, fetchAll } from '@/lib/api';
import { canWrite } from '@/lib/auth';
import { debounce, usePolling } from '@/lib/live';
import { bytes, dateTime, duration } from '@/lib/format';
import { PROTOCOLS, SESSION_STATUS } from '@/lib/status';
import { toast, toastError } from '@/lib/toast';
import StatusBadge from '@/components/StatusBadge.vue';
import Pagination from '@/components/Pagination.vue';
import EmptyState from '@/components/EmptyState.vue';
import Modal from '@/components/Modal.vue';

const route = useRoute();
const router = useRouter();

const sessions = ref([]);
const meta = ref(null);
const summary = ref(null);
const clients = ref([]);
const search = ref(route.query.q ?? '');

const SESSION_STATUS_ORDER = ['ACTIVE', 'CLOSED'];

const filters = computed(() => ({
    status: route.query.status || undefined,
    protocol: route.query.protocol || undefined,
    client_id: route.query.client_id || undefined,
    proxy_account_id: route.query.proxy_account_id || undefined,
    q: route.query.q || undefined,
    page: route.query.page || undefined,
}));
const hasFilters = computed(() =>
    Boolean(filters.value.status || filters.value.protocol || filters.value.client_id || filters.value.proxy_account_id || filters.value.q),
);

function setQuery(patch) {
    const query = { ...route.query, ...patch };
    if (!('page' in patch)) delete query.page;
    for (const key of Object.keys(query)) if (query[key] === '' || query[key] === undefined) delete query[key];
    router.replace({ query });
}

watch(search, debounce((value) => setQuery({ q: value.trim() }), 300));

const { loading, refresh } = usePolling(async () => {
    const [list, sum] = await Promise.all([
        api('/proxy-sessions', { query: { ...filters.value, per_page: 25 } }),
        api('/proxy-sessions/summary'),
    ]);
    sessions.value = list.data;
    meta.value = list.meta;
    summary.value = sum.data;
}, 5000);
watch(filters, () => refresh());

onMounted(async () => {
    clients.value = await fetchAll('/clients').catch(() => []);
});

// Terminate one live session.
const ending = ref(null); // the session pending confirmation
const working = ref(false);
async function terminate() {
    working.value = true;
    try {
        await api(`/proxy-sessions/${ending.value.id}/terminate`, { method: 'POST' });
        toast.success('Termination requested from the gateway.');
        ending.value = null;
        refresh();
    } catch (error) {
        toastError(error);
    } finally {
        working.value = false;
    }
}

const tiles = computed(() => [
    { label: 'Active sessions', value: summary.value ? summary.value.active_sessions.toLocaleString('pt-BR') : '—', icon: Activity, color: '#22d35e' },
    { label: 'Sessions (24 h)', value: summary.value ? summary.value.sessions_24h.toLocaleString('pt-BR') : '—', icon: PlugZap, color: '#54a2ff' },
    { label: 'Traffic (24 h)', value: summary.value ? bytes(summary.value.bytes_24h) : '—', icon: Gauge, color: '#ac4bff' },
]);
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4">
        <div class="grid gap-3 sm:grid-cols-3">
            <div v-for="t in tiles" :key="t.label" class="card flex flex-col gap-2 p-4">
                <span class="flex items-center gap-2 text-sm text-slate-600">
                    <component :is="t.icon" class="size-4 shrink-0" :style="{ color: t.color }" :stroke-width="2.25" aria-hidden="true" />
                    {{ t.label }}
                </span>
                <span class="num text-2xl font-semibold text-slate-900">{{ t.value }}</span>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full sm:w-72">
                <Search class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                <input v-model="search" class="input pl-9" type="search" placeholder="Search destination or IP" aria-label="Search" />
            </div>
            <select class="input w-auto" :value="route.query.protocol ?? ''" aria-label="Protocol" @change="setQuery({ protocol: $event.target.value })">
                <option value="">All protocols</option>
                <option v-for="(p, key) in PROTOCOLS" :key="key" :value="key">{{ p.label }}</option>
            </select>
            <select class="input w-auto" :value="route.query.client_id ?? ''" aria-label="Client" @change="setQuery({ client_id: $event.target.value })">
                <option value="">All clients</option>
                <option v-for="c in clients" :key="c.id" :value="String(c.id)">{{ c.name }}</option>
            </select>
            <button v-if="hasFilters" class="btn-ghost btn-sm" @click="(search = ''), router.replace({ query: {} })">
                <X class="size-4" /> Clear filters
            </button>
        </div>

        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter by status">
            <button
                v-for="key in SESSION_STATUS_ORDER"
                :key="key"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition"
                :class="route.query.status === key ? 'border-accent bg-accent text-black' : 'border-line bg-transparent text-slate-600 hover:border-accent hover:text-slate-900'"
                :aria-pressed="route.query.status === key"
                @click="setQuery({ status: route.query.status === key ? '' : key })"
            >
                <component :is="SESSION_STATUS[key].icon" class="size-3.5" :style="{ color: route.query.status === key ? '#000' : SESSION_STATUS[key].color }" />
                {{ SESSION_STATUS[key].label }}
            </button>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Account / client</th>
                            <th>Device</th>
                            <th>Protocol</th>
                            <th>Source → destination</th>
                            <th>Exit IP</th>
                            <th>Start</th>
                            <th>Duration</th>
                            <th class="text-right">Traffic</th>
                            <th v-if="canWrite()" class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="s in sessions" :key="s.id">
                            <td><StatusBadge :value="s.status" :map="SESSION_STATUS" /></td>
                            <td>
                                <RouterLink
                                    v-if="s.account"
                                    :to="{ name: 'proxy-account', params: { id: s.account.id } }"
                                    class="font-mono text-[13px] font-medium text-slate-900 hover:underline"
                                >
                                    {{ s.account.username }}
                                </RouterLink>
                                <span v-else class="text-slate-400">—</span>
                                <p class="text-xs text-slate-500">{{ s.account?.client?.name ?? 'No client' }}</p>
                            </td>
                            <td>
                                <RouterLink
                                    v-if="s.device"
                                    :to="{ name: 'device', params: { id: s.device.id } }"
                                    class="inline-flex items-center gap-1.5 hover:underline"
                                >
                                    <Cpu class="size-3.5 text-slate-400" />
                                    <span class="font-mono text-xs">{{ s.device.device_uid }}</span>
                                </RouterLink>
                                <span v-else class="text-slate-400">—</span>
                            </td>
                            <td class="text-xs whitespace-nowrap">{{ PROTOCOLS[s.protocol]?.label ?? s.protocol }}</td>
                            <td class="text-xs whitespace-nowrap">
                                <span class="font-mono text-slate-500">{{ s.source_ip }}</span>
                                <span class="mx-1 text-accent">→</span>
                                <span class="font-mono text-slate-900">{{ s.destination }}</span>
                            </td>
                            <td class="font-mono text-xs whitespace-nowrap">{{ s.exit_ip ?? '—' }}</td>
                            <td class="text-xs whitespace-nowrap text-slate-600">{{ dateTime(s.started_at) }}</td>
                            <td class="text-xs whitespace-nowrap text-slate-600">{{ duration(s.duration_seconds) }}</td>
                            <td class="num text-right whitespace-nowrap">
                                {{ bytes(s.total_bytes) }}
                                <p class="text-xs text-slate-500">
                                    <ArrowUpFromLine class="inline size-3 text-slate-400" /> {{ bytes(s.upload_bytes) }}
                                    <ArrowDownToLine class="ml-1 inline size-3 text-slate-400" /> {{ bytes(s.download_bytes) }}
                                </p>
                            </td>
                            <td v-if="canWrite()" class="text-right whitespace-nowrap">
                                <button v-if="s.status === 'ACTIVE'" class="btn-secondary btn-sm" @click="ending = s">Terminate</button>
                                <span v-else-if="s.termination_reason" class="text-xs text-slate-400">{{ s.termination_reason }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-if="!loading && !sessions.length"
                :icon="Activity"
                :title="hasFilters ? 'No sessions found' : 'No sessions yet'"
                :text="hasFilters ? '' : 'Sessions appear here as soon as a client passes traffic through a proxy account.'"
            />
            <Pagination :meta="meta" @page="(p) => setQuery({ page: String(p) })" />
        </div>

        <Modal v-if="ending" title="Terminate session" width="max-w-md" @close="ending = null">
            <p class="text-sm text-slate-600">
                Terminate the session of <span class="font-mono font-medium text-slate-900">{{ ending.account?.username }}</span>
                to <span class="font-mono text-slate-900">{{ ending.destination }}</span>? The gateway drops the connection afterward.
            </p>
            <template #footer>
                <button class="btn-ghost" :disabled="working" @click="ending = null">Cancel</button>
                <button class="btn-primary" :disabled="working" @click="terminate">Terminate session</button>
            </template>
        </Modal>
    </div>
</template>
