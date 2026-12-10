<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Cpu, Plus, Search, Shuffle, UserRound, X } from 'lucide-vue-next';
import { api, fetchAll } from '@/lib/api';
import { canWrite } from '@/lib/auth';
import { debounce, usePolling } from '@/lib/live';
import { bytes } from '@/lib/format';
import { PROXY_STATUS, PROXY_STATUS_ORDER, SELECTION_MODES } from '@/lib/status';
import StatusBadge from '@/components/StatusBadge.vue';
import Pagination from '@/components/Pagination.vue';
import EmptyState from '@/components/EmptyState.vue';

const route = useRoute();
const router = useRouter();

const accounts = ref([]);
const meta = ref(null);
const clients = ref([]);
const search = ref(route.query.q ?? '');

// Filters live in the URL (links from the client list and reloads keep them).
const selectedStatuses = computed(() => (route.query.status ? String(route.query.status).split(',') : []));
const filters = computed(() => ({
    status: route.query.status || undefined,
    selection_mode: route.query.selection_mode || undefined,
    client_id: route.query.client_id || undefined,
    q: route.query.q || undefined,
    page: route.query.page || undefined,
}));
const hasFilters = computed(() => Boolean(filters.value.status || filters.value.selection_mode || filters.value.client_id || filters.value.q));

function setQuery(patch) {
    const query = { ...route.query, ...patch };
    if (!('page' in patch)) delete query.page;
    for (const key of Object.keys(query)) if (query[key] === '' || query[key] === undefined) delete query[key];
    router.replace({ query });
}

function toggleStatus(key) {
    const set = new Set(selectedStatuses.value);
    set.has(key) ? set.delete(key) : set.add(key);
    setQuery({ status: [...set].join(',') });
}

watch(search, debounce((value) => setQuery({ q: value.trim() }), 300));

const { loading, refresh } = usePolling(async () => {
    const result = await api('/proxy-accounts', { query: { ...filters.value, per_page: 25 } });
    accounts.value = result.data;
    meta.value = result.meta;
}, 10000);
watch(filters, () => refresh());

onMounted(async () => {
    clients.value = await fetchAll('/clients').catch(() => []);
});

// Share of the data package already used, 0..100.
function usedPercent(a) {
    const limit = a.limits.max_total_bytes;
    return limit ? Math.min(100, Math.round((a.usage.total_bytes / limit) * 100)) : 0;
}
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4">
        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full sm:w-72">
                <Search class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                <input v-model="search" class="input pl-9" type="search" placeholder="Search username or description" aria-label="Search" />
            </div>
            <select class="input w-auto" :value="route.query.selection_mode ?? ''" aria-label="Mode" @change="setQuery({ selection_mode: $event.target.value })">
                <option value="">All modes</option>
                <option v-for="(m, key) in SELECTION_MODES" :key="key" :value="key">{{ m.label }}</option>
            </select>
            <select class="input w-auto" :value="route.query.client_id ?? ''" aria-label="Client" @change="setQuery({ client_id: $event.target.value })">
                <option value="">All clients</option>
                <option v-for="c in clients" :key="c.id" :value="String(c.id)">{{ c.name }}</option>
            </select>
            <button v-if="hasFilters" class="btn-ghost btn-sm" @click="(search = ''), router.replace({ query: {} })">
                <X class="size-4" /> Clear filters
            </button>
            <div v-if="canWrite()" class="ml-auto flex flex-wrap gap-2">
                <RouterLink class="btn-secondary" :to="{ name: 'proxy-account-new', query: { modo: 'FIXED' } }">
                    <Cpu class="size-4" /> Generate proxy · specific device
                </RouterLink>
                <RouterLink class="btn-primary" :to="{ name: 'proxy-account-new', query: { modo: 'RANDOM_POOL' } }">
                    <Shuffle class="size-4" /> Generate proxy · pool
                </RouterLink>
            </div>
        </div>
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter by status">
            <button
                v-for="key in PROXY_STATUS_ORDER"
                :key="key"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition"
                :class="selectedStatuses.includes(key) ? 'border-accent bg-accent text-black' : 'border-line bg-transparent text-slate-600 hover:border-accent hover:text-slate-900'"
                :aria-pressed="selectedStatuses.includes(key)"
                @click="toggleStatus(key)"
            >
                <component :is="PROXY_STATUS[key].icon" class="size-3.5" :style="{ color: selectedStatuses.includes(key) ? '#000' : PROXY_STATUS[key].color }" />
                {{ PROXY_STATUS[key].label }}
            </button>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Username</th>
                            <th>Client</th>
                            <th>Exit</th>
                            <th>Allowance</th>
                            <th>Remaining</th>
                            <th class="text-right">Sessions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="a in accounts" :key="a.id" class="clickable" @click="router.push({ name: 'proxy-account', params: { id: a.id } })">
                            <td><StatusBadge :value="a.status" :map="PROXY_STATUS" /></td>
                            <td>
                                <RouterLink :to="{ name: 'proxy-account', params: { id: a.id } }" class="font-mono text-[13px] font-medium text-slate-900 hover:underline" @click.stop>
                                    {{ a.username }}
                                </RouterLink>
                                <p v-if="a.description" class="max-w-56 truncate text-xs text-slate-500">{{ a.description }}</p>
                            </td>
                            <td>{{ a.client?.name ?? '—' }}</td>
                            <td>
                                <template v-if="a.selection_mode === 'FIXED'">
                                    <span class="inline-flex items-center gap-1.5"><Cpu class="size-3.5 text-slate-400" /> <span class="font-mono text-xs">{{ a.fixed_device?.device_uid ?? '—' }}</span></span>
                                    <p v-if="a.fixed_device?.public_ip" class="font-mono text-xs text-slate-500">{{ a.fixed_device.public_ip }}</p>
                                </template>
                                <span v-else class="inline-flex items-center gap-1.5">
                                    <Shuffle class="size-3.5 text-slate-400" />
                                    {{ a.pool.scope === 'SELECTED' ? `Pool of ${a.pool.devices.length}` : 'Full pool' }}
                                </span>
                            </td>
                                            <td class="num min-w-36 whitespace-nowrap">
                                {{ bytes(a.usage.total_bytes) }} <span class="text-slate-500">/ {{ bytes(a.limits.max_total_bytes) }}</span>
                                <div class="mt-1 h-1.5 overflow-hidden rounded-none border border-line bg-black" role="presentation">
                                    <div
                                        class="h-full"
                                        :style="{ width: `${usedPercent(a)}%`, background: a.status === 'LIMIT_REACHED' ? '#ff8a4c' : '#54a2ff' }"
                                    />
                                </div>
                            </td>
                            <td class="num whitespace-nowrap">{{ a.status === 'LIMIT_REACHED' ? 'exhausted' : bytes(a.usage.remaining_bytes) }}</td>
                            <td class="num text-right">{{ a.usage.active_sessions ?? 0 }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-if="!loading && !accounts.length"
                :icon="UserRound"
                :title="hasFilters ? 'No accounts found' : 'No proxy accounts'"
                :text="hasFilters ? '' : 'Generate an account for a specific device or for the pool of online devices.'"
            />
            <Pagination :meta="meta" @page="(p) => setQuery({ page: String(p) })" />
        </div>
    </div>
</template>
