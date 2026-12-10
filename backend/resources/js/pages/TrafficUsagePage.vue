<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowDownToLine, ArrowUpFromLine, BarChart3, Cpu, Gauge, PlugZap, UserRound } from 'lucide-vue-next';
import { api } from '@/lib/api';
import { usePolling } from '@/lib/live';
import { bytes, date } from '@/lib/format';
import EmptyState from '@/components/EmptyState.vue';

const route = useRoute();
const router = useRouter();

// Download vs upload — a CVD-safe pair (validated on the dark surface); never
// color alone: a legend, value labels and the table view below carry identity too.
const DOWNLOAD = '#3b82f6';
const UPLOAD = '#f99c00';
const PLOT_H = 200; // px, bar plot height

const usage = ref(null);
const hovered = ref(null); // index of the day under the cursor

const PRESETS = [
    { days: 7, label: '7 days' },
    { days: 30, label: '30 days' },
    { days: 90, label: '90 days' },
];

function isoDaysAgo(n) {
    const d = new Date();
    d.setDate(d.getDate() - n);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

const range = computed(() => ({ from: route.query.from || undefined, to: route.query.to || undefined }));
const activePreset = computed(() => {
    if (range.value.from || range.value.to) return null;
    return 30; // backend default window
});

function selectPreset(days) {
    router.replace({ query: { from: isoDaysAgo(days - 1), to: isoDaysAgo(0) } });
}

const { loading, refresh } = usePolling(async () => {
    const result = await api('/proxy/usage', { query: range.value });
    usage.value = result.data;
}, 30000);
watch(range, () => refresh());

const totals = computed(() => usage.value?.totals ?? { upload_bytes: 0, download_bytes: 0, total_bytes: 0, sessions: 0 });
const series = computed(() => usage.value?.series ?? []);
const seriesMax = computed(() => Math.max(1, ...series.value.map((d) => d.total_bytes)));
const hasData = computed(() => totals.value.total_bytes > 0);

function h(value) {
    return Math.round((value / seriesMax.value) * PLOT_H);
}

// Top lists share one scale so the bars are comparable.
const accountMax = computed(() => Math.max(1, ...(usage.value?.by_account ?? []).map((a) => a.total_bytes)));
const deviceMax = computed(() => Math.max(1, ...(usage.value?.by_device ?? []).map((d) => d.total_bytes)));

const tiles = computed(() => [
    { label: 'Total traffic', value: bytes(totals.value.total_bytes), icon: Gauge, color: '#ac4bff' },
    { label: 'Download', value: bytes(totals.value.download_bytes), icon: ArrowDownToLine, color: DOWNLOAD },
    { label: 'Upload', value: bytes(totals.value.upload_bytes), icon: ArrowUpFromLine, color: UPLOAD },
    { label: 'Sessions', value: totals.value.sessions.toLocaleString('pt-BR'), icon: PlugZap, color: '#22d35e' },
]);
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-4">
        <!-- Period -->
        <div class="flex flex-wrap items-center gap-3">
            <div class="flex rounded-md border border-line bg-surface p-0.5" role="group" aria-label="Period">
                <button
                    v-for="p in PRESETS"
                    :key="p.days"
                    type="button"
                    class="rounded px-3 py-1 text-sm font-medium transition"
                    :class="activePreset === p.days ? 'bg-accent text-black' : 'text-slate-600 hover:text-slate-900'"
                    :aria-pressed="activePreset === p.days"
                    @click="selectPreset(p.days)"
                >
                    {{ p.label }}
                </button>
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-600">
                <label class="sr-only" for="from">From</label>
                <input id="from" class="input w-auto" type="date" :value="route.query.from ?? ''" @change="router.replace({ query: { ...route.query, from: $event.target.value } })" />
                <span>to</span>
                <label class="sr-only" for="to">To</label>
                <input id="to" class="input w-auto" type="date" :value="route.query.to ?? ''" @change="router.replace({ query: { ...route.query, to: $event.target.value } })" />
            </div>
            <span v-if="usage" class="num text-xs text-slate-400">{{ date(usage.range.from) }} – {{ date(usage.range.to) }}</span>
        </div>

        <!-- Totals -->
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div v-for="t in tiles" :key="t.label" class="card flex flex-col gap-2 p-4">
                <span class="flex items-center gap-2 text-sm text-slate-600">
                    <component :is="t.icon" class="size-4 shrink-0" :style="{ color: t.color }" :stroke-width="2.25" aria-hidden="true" />
                    {{ t.label }}
                </span>
                <span class="num text-2xl font-semibold text-slate-900">{{ usage ? t.value : '—' }}</span>
            </div>
        </div>

        <!-- Daily traffic -->
        <div class="card p-4">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-semibold text-slate-900">Traffic per day</h2>
                <div class="flex items-center gap-4 text-xs text-slate-600">
                    <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded-sm" :style="{ background: DOWNLOAD }" /> Download</span>
                    <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded-sm" :style="{ background: UPLOAD }" /> Upload</span>
                </div>
            </div>

            <EmptyState
                v-if="!loading && !hasData"
                :icon="BarChart3"
                title="No traffic in this period"
                text="No proxy account passed traffic on these dates."
            />

            <div v-else class="relative">
                <!-- top gridline labelled with the peak day -->
                <div class="pointer-events-none absolute inset-x-0 top-0 flex items-center gap-2">
                    <span class="num text-[11px] text-slate-400">{{ bytes(seriesMax) }}</span>
                    <span class="h-px flex-1 bg-slate-100" />
                </div>
                <div class="flex items-end gap-[2px] overflow-visible pt-5" :style="{ height: `${PLOT_H + 20}px` }">
                    <div
                        v-for="(d, i) in series"
                        :key="d.date"
                        class="group relative flex flex-1 flex-col justify-end"
                        :style="{ height: `${PLOT_H}px` }"
                        @mouseenter="hovered = i"
                        @mouseleave="hovered = null"
                    >
                        <!-- upload (top) -->
                        <div
                            v-if="d.upload_bytes"
                            :style="{ height: `${h(d.upload_bytes)}px`, background: UPLOAD, marginBottom: d.download_bytes ? '2px' : '0' }"
                            class="rounded-t-[3px]"
                        />
                        <!-- download (bottom) -->
                        <div
                            :style="{ height: `${Math.max(d.total_bytes ? 2 : 0, h(d.download_bytes))}px`, background: DOWNLOAD }"
                            :class="d.upload_bytes ? '' : 'rounded-t-[3px]'"
                        />
                        <!-- hover highlight + tooltip -->
                        <div class="pointer-events-none absolute inset-0 rounded-sm transition" :class="hovered === i ? 'bg-white/5' : ''" />
                        <div
                            v-if="hovered === i"
                            class="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 w-40 -translate-x-1/2 rounded-md border border-line bg-elevated p-2 text-xs shadow-lg"
                        >
                            <p class="num font-medium text-slate-900">{{ date(d.date) }}</p>
                            <p class="num mt-1 flex justify-between"><span class="text-slate-500">Total</span> {{ bytes(d.total_bytes) }}</p>
                            <p class="num flex justify-between"><span :style="{ color: DOWNLOAD }">Download</span> {{ bytes(d.download_bytes) }}</p>
                            <p class="num flex justify-between"><span :style="{ color: UPLOAD }">Upload</span> {{ bytes(d.upload_bytes) }}</p>
                        </div>
                    </div>
                </div>
                <!-- sparse date axis -->
                <div class="mt-1 flex gap-[2px] text-[10px] text-slate-400">
                    <div v-for="(d, i) in series" :key="d.date" class="num flex-1 text-center">
                        <span v-if="series.length <= 10 || i % Math.ceil(series.length / 8) === 0">{{ date(d.date).slice(0, 5) }}</span>
                    </div>
                </div>

                <!-- table view (accessibility + exact values) -->
                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer text-slate-500 hover:text-slate-700">View data as a table</summary>
                    <div class="mt-2 max-h-64 overflow-y-auto rounded-lg border border-slate-200">
                        <table class="table">
                            <thead><tr><th>Day</th><th class="text-right">Download</th><th class="text-right">Upload</th><th class="text-right">Total</th></tr></thead>
                            <tbody>
                                <tr v-for="d in series" :key="d.date">
                                    <td class="num">{{ date(d.date) }}</td>
                                    <td class="num text-right">{{ bytes(d.download_bytes) }}</td>
                                    <td class="num text-right">{{ bytes(d.upload_bytes) }}</td>
                                    <td class="num text-right font-medium">{{ bytes(d.total_bytes) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </details>
            </div>
        </div>

        <!-- Top accounts & devices -->
        <div class="grid gap-4 lg:grid-cols-2">
            <div class="card p-4">
                <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-900"><UserRound class="size-4 text-slate-400" /> Top accounts by usage</h2>
                <EmptyState v-if="!loading && !(usage?.by_account ?? []).length" :icon="UserRound" title="No usage in this period" />
                <ul v-else class="space-y-2.5">
                    <li v-for="a in usage?.by_account ?? []" :key="a.account.id">
                        <div class="flex items-baseline justify-between gap-2 text-sm">
                            <RouterLink :to="{ name: 'proxy-account', params: { id: a.account.id } }" class="truncate font-mono text-[13px] text-slate-900 hover:underline">
                                {{ a.account.username ?? `#${a.account.id}` }}
                            </RouterLink>
                            <span class="num shrink-0 font-medium text-slate-900">{{ bytes(a.total_bytes) }}</span>
                        </div>
                        <div class="mt-1 flex items-center gap-2">
                            <div class="h-1.5 flex-1 overflow-hidden rounded-none border border-line bg-black">
                                <div class="h-full" :style="{ width: `${Math.round((a.total_bytes / accountMax) * 100)}%`, background: DOWNLOAD }" />
                            </div>
                            <span class="w-20 shrink-0 truncate text-right text-xs text-slate-400">{{ a.account.client?.name ?? 'No client' }}</span>
                        </div>
                    </li>
                </ul>
            </div>

            <div class="card p-4">
                <h2 class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-900"><Cpu class="size-4 text-slate-400" /> Top serving devices</h2>
                <EmptyState v-if="!loading && !(usage?.by_device ?? []).length" :icon="Cpu" title="No usage in this period" />
                <ul v-else class="space-y-2.5">
                    <li v-for="d in usage?.by_device ?? []" :key="d.device.id">
                        <div class="flex items-baseline justify-between gap-2 text-sm">
                            <RouterLink :to="{ name: 'device', params: { id: d.device.id } }" class="truncate font-mono text-[13px] text-slate-900 hover:underline">
                                {{ d.device.name || d.device.device_uid || `#${d.device.id}` }}
                            </RouterLink>
                            <span class="num shrink-0 font-medium text-slate-900">{{ bytes(d.total_bytes) }}</span>
                        </div>
                        <div class="mt-1 flex items-center gap-2">
                            <div class="h-1.5 flex-1 overflow-hidden rounded-none border border-line bg-black">
                                <div class="h-full" :style="{ width: `${Math.round((d.total_bytes / deviceMax) * 100)}%`, background: DOWNLOAD }" />
                            </div>
                            <span class="num w-20 shrink-0 text-right text-xs text-slate-400">{{ d.sessions }} sessions</span>
                        </div>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</template>
