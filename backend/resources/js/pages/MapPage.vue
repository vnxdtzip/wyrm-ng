<script setup>
import { computed, ref, shallowRef } from 'vue';
import { useRouter } from 'vue-router';
import { Globe, Map as MapIcon, MapPinOff, Radio } from 'lucide-vue-next';
import GeoCanvas from '@/components/GeoCanvas.vue';
import { api, fetchAll } from '@/lib/api';
import { now, usePolling } from '@/lib/live';
import { DEVICE_STATUS, DEVICE_STATUS_ORDER } from '@/lib/status';

const router = useRouter();
const geo = ref(null);
const mode = ref('2d');
const devices = ref([]);
const feed = ref([]); // recent live requests (newest first)
let cursor = null;

const statusColor = (s) => DEVICE_STATUS[s]?.color ?? '#8c8c98';
const hasCoords = (lat, lon) => lat !== null && lat !== undefined && lon !== null && lon !== undefined;

const markers = computed(() =>
    devices.value
        .map((d) => {
            const loc = d.network?.location ?? {};
            if (!hasCoords(loc.latitude, loc.longitude)) return null;
            return { id: d.id, lat: loc.latitude, lon: loc.longitude, color: statusColor(d.status), label: d.name || d.device_uid };
        })
        .filter(Boolean),
);
const unplaced = computed(() =>
    devices.value.filter((d) => !hasCoords(d.network?.location?.latitude, d.network?.location?.longitude)),
);
const counts = computed(() => {
    const c = {};
    for (const d of devices.value) if (hasCoords(d.network?.location?.latitude, d.network?.location?.longitude)) c[d.status] = (c[d.status] ?? 0) + 1;
    return c;
});

usePolling(async () => {
    devices.value = await fetchAll('/devices');
}, 15000);

// Live request feed (~2 s): animate an arc per new session, keep a short log.
usePolling(async () => {
    const res = await api('/activity/live', { query: cursor ? { since: cursor } : {} });
    const payload = res?.data ?? {};
    cursor = payload.server_time ?? cursor;

    for (const e of payload.events ?? []) {
        if (!e.origin || !hasCoords(e.dest?.lat, e.dest?.lon)) continue;
        const color = statusColor(e.origin.status);
        geo.value?.spawn({
            id: e.id,
            from: [e.origin.lon, e.origin.lat],
            to: [e.dest.lon, e.dest.lat],
            color,
        });
        feed.value.unshift({
            id: e.id,
            at: Date.now(),
            device: e.origin.name,
            host: e.dest.host,
            country: e.dest.country,
            color,
        });
    }
    if (feed.value.length > 50) feed.value.length = 50;
}, 2000);

const ago = (ts) => {
    const s = Math.max(0, Math.round((now.value - ts) / 1000));
    if (s < 60) return `${s}s`;
    if (s < 3600) return `${Math.floor(s / 60)}m`;
    return `${Math.floor(s / 3600)}h`;
};
</script>

<template>
    <div class="mx-auto grid max-w-7xl gap-4 lg:grid-cols-4">
        <div class="card relative overflow-hidden lg:col-span-3">
            <!-- 2D / 3D toggle -->
            <div class="absolute top-3 left-3 z-10 flex overflow-hidden rounded-md border border-line-strong bg-black/70 backdrop-blur">
                <button
                    class="flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold"
                    :class="mode === '2d' ? 'bg-white/10 text-slate-900' : 'text-slate-500 hover:text-slate-700'"
                    @click="mode = '2d'"
                >
                    <MapIcon class="size-3.5" /> 2D
                </button>
                <button
                    class="flex items-center gap-1.5 px-3 py-1.5 text-xs font-semibold"
                    :class="mode === '3d' ? 'bg-white/10 text-slate-900' : 'text-slate-500 hover:text-slate-700'"
                    @click="mode = '3d'"
                >
                    <Globe class="size-3.5" /> 3D
                </button>
            </div>

            <div class="h-[calc(100vh-9rem)] min-h-[440px] w-full" role="region" aria-label="Device map">
                <GeoCanvas ref="geo" :mode="mode" :markers="markers" @select="(id) => router.push({ name: 'device', params: { id } })" />
            </div>
        </div>

        <aside class="space-y-4">
            <div class="card p-4">
                <h2 class="mb-3 text-sm font-semibold text-slate-900">Legend</h2>
                <ul class="space-y-2 text-sm text-slate-700">
                    <li v-for="key in DEVICE_STATUS_ORDER" :key="key" class="flex items-center gap-2">
                        <span class="size-3 rounded-full ring-2 ring-white" :style="{ backgroundColor: DEVICE_STATUS[key].color }" />
                        <component :is="DEVICE_STATUS[key].icon" class="size-3.5" :style="{ color: DEVICE_STATUS[key].color }" />
                        <span class="flex-1">{{ DEVICE_STATUS[key].label }}</span>
                        <span class="num text-slate-500">{{ counts[key] ?? 0 }}</span>
                    </li>
                </ul>
                <p class="mt-3 text-xs text-slate-500">Drag to rotate the 3D globe. Click a device to open it.</p>
            </div>

            <div class="card p-4">
                <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-900">
                    <Radio class="size-4 text-emerald-400" /> Live requests
                </h2>
                <ul v-if="feed.length" class="space-y-1.5 text-xs">
                    <li v-for="e in feed" :key="e.id" class="flex items-center gap-2">
                        <span class="size-2 shrink-0 rounded-full" :style="{ backgroundColor: e.color }" />
                        <span class="flex-1 truncate text-slate-700">{{ e.device }} <span class="text-slate-500">→</span> {{ e.host }}</span>
                        <span class="num shrink-0 text-slate-500">{{ e.country || '—' }}</span>
                        <span class="num shrink-0 text-slate-600">{{ ago(e.at) }}</span>
                    </li>
                </ul>
                <p v-else class="text-xs text-slate-500">Waiting for traffic… arcs appear here as requests leave the devices.</p>
            </div>

            <div v-if="unplaced.length" class="card p-4">
                <h2 class="mb-2 flex items-center gap-2 text-sm font-semibold text-slate-900"><MapPinOff class="size-4 text-slate-400" /> No location</h2>
                <p class="mb-3 text-xs text-slate-500">
                    The position comes from the public IP. Without a geolocation source, or with the backend on the same LAN as the ESP32, there is
                    no location.
                </p>
                <ul class="space-y-1.5 text-sm">
                    <li v-for="d in unplaced" :key="`d${d.id}`">
                        <RouterLink :to="{ name: 'device', params: { id: d.id } }" class="text-brand-600 hover:underline">{{ d.name || d.device_uid }}</RouterLink>
                    </li>
                </ul>
            </div>
        </aside>
    </div>
</template>
