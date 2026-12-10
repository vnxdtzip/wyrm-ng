<script setup>
import { computed, onMounted, onUnmounted, ref, shallowRef } from 'vue';
import { useRouter } from 'vue-router';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { MapPinOff } from 'lucide-vue-next';
import { fetchAll } from '@/lib/api';
import { usePolling } from '@/lib/live';
import { DEVICE_STATUS, DEVICE_STATUS_ORDER } from '@/lib/status';

const router = useRouter();
const mapEl = ref(null);
const map = shallowRef(null);
const layer = shallowRef(null);
const devices = ref([]);
let fitted = false;

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const hasCoords = (lat, lon) => lat !== null && lat !== undefined && lon !== null && lon !== undefined;

// A device sits at the GeoIP estimate of its public IP (approximate).
const placed = computed(() =>
    devices.value.map((d) => {
        const loc = d.network.location;
        if (hasCoords(loc.latitude, loc.longitude)) return { device: d, lat: loc.latitude, lon: loc.longitude, source: 'GeoIP (approximate)' };
        return { device: d, lat: null, lon: null, source: null };
    }),
);
const unplacedDevices = computed(() => placed.value.filter((p) => p.lat === null).map((p) => p.device));
const counts = computed(() => {
    const c = {};
    for (const p of placed.value) if (p.lat !== null) c[p.device.status] = (c[p.device.status] ?? 0) + 1;
    return c;
});

function render() {
    if (!map.value) return;
    layer.value?.remove();
    const group = L.featureGroup();
    const stacked = new Map(); // same point → small offset so markers don't hide each other

    for (const p of placed.value) {
        if (p.lat === null) continue;
        const key = `${p.lat.toFixed(5)},${p.lon.toFixed(5)}`;
        const n = stacked.get(key) ?? 0;
        stacked.set(key, n + 1);
        const angle = n * 2.4;
        const offset = n === 0 ? 0 : 0.00025 * Math.sqrt(n);
        const status = DEVICE_STATUS[p.device.status] ?? { label: p.device.status, color: '#8c8c98' };

        L.circleMarker([p.lat + offset * Math.sin(angle), p.lon + offset * Math.cos(angle)], {
            radius: 9,
            color: '#ffffff', // 2px surface ring keeps overlapping markers apart
            weight: 2,
            fillColor: status.color,
            fillOpacity: 1,
        })
            .bindTooltip(
                `<strong>${esc(p.device.name || p.device.device_uid)}</strong><br>${esc(status.label)}` +
                    `<br><span style="color:#8c8c98">Position: ${esc(p.source)}</span>`,
                { direction: 'top', offset: [0, -8] },
            )
            .on('click', () => router.push({ name: 'device', params: { id: p.device.id } }))
            .addTo(group);
    }

    group.addTo(map.value);
    layer.value = group;
    if (!fitted && group.getLayers().length) {
        map.value.fitBounds(group.getBounds().pad(0.3), { maxZoom: 15 });
        fitted = true;
    }
}

usePolling(async () => {
    devices.value = await fetchAll('/devices');
    render();
}, 15000);

onMounted(() => {
    map.value = L.map(mapEl.value, { zoomControl: true }).setView([-14.235, -51.925], 4); // Brazil
    // Dark basemap (CARTO dark_all) to match the panel theme — real dark tiles
    // instead of CSS-inverting the light OSM tiles.
    L.tileLayer('https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png', {
        maxZoom: 20,
        subdomains: 'abcd',
        detectRetina: true,
        attribution:
            '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors &copy; <a href="https://carto.com/attributions">CARTO</a>',
    }).addTo(map.value);
    render();
});
onUnmounted(() => map.value?.remove());
</script>

<template>
    <div class="mx-auto grid max-w-7xl gap-4 lg:grid-cols-4">
        <div class="card overflow-hidden lg:col-span-3">
            <div ref="mapEl" class="h-[calc(100vh-9rem)] min-h-[420px] w-full" role="region" aria-label="Device map" />
        </div>

        <aside class="space-y-4">
            <div class="card p-4">
                <h2 class="mb-3 text-sm font-semibold text-slate-900">Legend</h2>
                <ul class="space-y-2 text-sm text-slate-700">
                    <li v-for="key in DEVICE_STATUS_ORDER" :key="key" class="flex items-center gap-2">
                        <span class="size-3 rounded-full ring-2 ring-white" :style="{ backgroundColor: DEVICE_STATUS[key].color, boxShadow: '0 0 0 1px #8c8c98' }" />
                        <component :is="DEVICE_STATUS[key].icon" class="size-3.5" :style="{ color: DEVICE_STATUS[key].color }" />
                        <span class="flex-1">{{ DEVICE_STATUS[key].label }}</span>
                        <span class="num text-slate-500">{{ counts[key] ?? 0 }}</span>
                    </li>
                </ul>
                <p class="mt-3 text-xs text-slate-500">Click a device to see its details.</p>
            </div>

            <div v-if="unplacedDevices.length" class="card p-4">
                <h2 class="mb-2 flex items-center gap-2 text-sm font-semibold text-slate-900"><MapPinOff class="size-4 text-slate-400" /> No location</h2>
                <p class="mb-3 text-xs text-slate-500">
                    The position comes from the public IP. Without the GeoLite2 databases configured, or with the backend on the same local network
                    as the ESP32, there is no location.
                </p>
                <ul class="space-y-1.5 text-sm">
                    <li v-for="d in unplacedDevices" :key="`d${d.id}`">
                        <RouterLink :to="{ name: 'device', params: { id: d.id } }" class="text-brand-600 hover:underline">{{ d.name || d.device_uid }}</RouterLink>
                    </li>
                </ul>
            </div>
        </aside>
    </div>
</template>
