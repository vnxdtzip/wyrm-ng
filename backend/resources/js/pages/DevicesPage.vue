<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Cpu, Search, X } from 'lucide-vue-next';
import { api } from '@/lib/api';
import { debounce, now, usePolling } from '@/lib/live';
import { dateTime, duration, relative } from '@/lib/format';
import { DEVICE_STATUS, DEVICE_STATUS_ORDER } from '@/lib/status';
import StatusBadge from '@/components/StatusBadge.vue';
import RssiMeter from '@/components/RssiMeter.vue';
import Pagination from '@/components/Pagination.vue';
import EmptyState from '@/components/EmptyState.vue';

const route = useRoute();
const router = useRouter();

const devices = ref([]);
const meta = ref(null);
const search = ref(route.query.q ?? '');

// Filters live in the URL, so links from the dashboard and reloads keep them.
const selectedStatuses = computed(() => (route.query.status ? String(route.query.status).split(',') : []));
const filters = computed(() => ({
    status: route.query.status || undefined,
    q: route.query.q || undefined,
    page: route.query.page || undefined,
}));
const hasFilters = computed(() => Boolean(filters.value.status || filters.value.q));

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

const pushSearch = debounce((value) => setQuery({ q: value.trim() }), 300);
watch(search, pushSearch);

const { loading, refresh } = usePolling(async () => {
    const result = await api('/devices', { query: { ...filters.value, per_page: 25 } });
    devices.value = result.data;
    meta.value = result.meta;
}, 5000);
watch(filters, () => refresh());

</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4">
        <!-- Filters: one row above the table -->
        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full sm:w-72">
                <Search class="pointer-events-none absolute top-2.5 left-3 size-4 text-slate-400" />
                <input v-model="search" class="input pl-9" type="search" placeholder="Search UID, name, SSID or IP" aria-label="Search" />
            </div>
            <button v-if="hasFilters" class="btn-ghost btn-sm" @click="(search = ''), router.replace({ query: {} })">
                <X class="size-4" /> Clear filters
            </button>
        </div>
        <div class="flex flex-wrap gap-2" role="group" aria-label="Filter by status">
            <button
                v-for="key in DEVICE_STATUS_ORDER"
                :key="key"
                type="button"
                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium transition"
                :class="selectedStatuses.includes(key) ? 'border-accent bg-accent text-black' : 'border-line bg-transparent text-slate-600 hover:border-accent hover:text-slate-900'"
                :aria-pressed="selectedStatuses.includes(key)"
                @click="toggleStatus(key)"
            >
                <component :is="DEVICE_STATUS[key].icon" class="size-3.5" :style="{ color: selectedStatuses.includes(key) ? '#000' : DEVICE_STATUS[key].color }" />
                {{ DEVICE_STATUS[key].label }}
            </button>
        </div>

        <div class="card overflow-hidden">
            <div class="overflow-x-auto">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Device</th>
                            <th>Wi-Fi</th>
                            <th>Local IP</th>
                            <th>Public IP</th>
                            <th>Firmware</th>
                            <th>Uptime</th>
                            <th>Last heartbeat</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="d in devices" :key="d.id" class="clickable" @click="router.push({ name: 'device', params: { id: d.id } })">
                            <td><StatusBadge :value="d.status" /></td>
                            <td>
                                <RouterLink :to="{ name: 'device', params: { id: d.id } }" class="font-medium text-slate-900 hover:underline" @click.stop>
                                    {{ d.name || d.device_uid }}
                                </RouterLink>
                                <p v-if="d.name" class="font-mono text-xs text-slate-500">{{ d.device_uid }}</p>
                            </td>
                            <td>
                                <div class="flex items-center gap-3">
                                    <span class="max-w-36 truncate">{{ d.wifi.ssid ?? '—' }}</span>
                                    <RssiMeter :rssi="d.wifi.rssi" />
                                </div>
                            </td>
                            <td class="num font-mono text-xs">{{ d.wifi.local_ip ?? '—' }}</td>
                            <td class="num font-mono text-xs">{{ d.network.public_ip ?? '—' }}</td>
                            <td class="text-xs">{{ d.hardware.firmware_version ?? '—' }}</td>
                            <td class="num text-xs whitespace-nowrap">{{ duration(d.system.uptime_seconds) }}</td>
                            <td class="text-xs whitespace-nowrap" :title="dateTime(d.heartbeat.last_at)">{{ relative(d.heartbeat.last_at, now) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState
                v-if="!loading && !devices.length"
                :icon="Cpu"
                :title="hasFilters ? 'No devices match these filters' : 'No devices yet'"
                :text="hasFilters ? '' : 'Power on an ESP32 with the fleet firmware. As soon as it joins Wi-Fi, it shows up here on its own.'"
            />
            <Pagination :meta="meta" @page="(p) => setQuery({ page: String(p) })" />
        </div>

    </div>
</template>
