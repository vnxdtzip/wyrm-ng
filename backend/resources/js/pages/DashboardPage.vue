<script setup>
import { computed, ref } from 'vue';
import { AlertTriangle, CheckCircle2, Cpu, History, PlugZap, UserRound } from 'lucide-vue-next';
import { api } from '@/lib/api';
import { now, usePolling } from '@/lib/live';
import { number, relative, dateTime } from '@/lib/format';
import { DEVICE_STATUS, DEVICE_STATUS_ORDER, EVENT_LABELS, describeEvent } from '@/lib/status';
import FleetBar from '@/components/FleetBar.vue';
import StatTile from '@/components/StatTile.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import RssiMeter from '@/components/RssiMeter.vue';
import EmptyState from '@/components/EmptyState.vue';

const summary = ref(null);
const devices = ref([]);

const { loading } = usePolling(async () => {
    const [dash, list] = await Promise.all([api('/dashboard'), api('/devices', { query: { per_page: 8 } })]);
    summary.value = dash;
    devices.value = list.data;
}, 5000);

const counts = computed(() => summary.value?.devices.by_status ?? {});
const total = computed(() => summary.value?.devices.total ?? 0);
const online = computed(() => counts.value.ONLINE ?? 0);
const attention = computed(() => (counts.value.OFFLINE ?? 0) + (counts.value.ERROR ?? 0));
</script>

<template>
    <div class="mx-auto max-w-7xl space-y-6">
        <!-- Headline + fleet composition -->
        <section class="grid gap-4 lg:grid-cols-3">
            <div class="card p-6 lg:col-span-2">
                <p class="text-sm text-slate-600">Devices online</p>
                <p class="mt-1 flex items-baseline gap-2">
                    <span class="text-5xl font-semibold text-slate-900">{{ summary ? number(online) : '—' }}</span>
                    <span class="text-lg text-slate-500">of {{ number(total) }}</span>
                </p>
                <p v-if="attention > 0" class="mt-2 inline-flex items-center gap-1.5 text-sm text-slate-700">
                    <AlertTriangle class="size-4" style="color: #ff5a5a" aria-hidden="true" />
                    {{ attention }} {{ attention === 1 ? 'device needs' : 'devices need' }} attention
                </p>
                <div class="mt-5">
                    <FleetBar :counts="counts" />
                </div>
            </div>

            <div class="card divide-y divide-line">
                <RouterLink :to="{ name: 'proxy-accounts', query: { status: 'ACTIVE' } }" class="flex items-center gap-4 p-5 hover:bg-elevated">
                    <UserRound class="size-5 text-slate-400" />
                    <div class="flex-1">
                        <p class="text-sm text-slate-600">Active proxy accounts</p>
                        <p class="text-2xl font-semibold text-slate-900">{{ summary ? number(summary.proxy_accounts.by_status.ACTIVE) : '—' }}</p>
                    </div>
                    <span class="text-right text-xs text-slate-500">
                        {{ summary ? number(summary.proxy_accounts.active_sessions) : '—' }} open sessions
                    </span>
                </RouterLink>
                <div class="flex items-center gap-4 p-5">
                    <PlugZap class="size-5 text-slate-400" />
                    <div class="flex-1">
                        <p class="text-sm text-slate-600">Auto-enrollment</p>
                        <p v-if="!summary" class="text-2xl font-semibold text-slate-900">—</p>
                        <p v-else-if="summary.devices.enrollment_enabled" class="mt-0.5 inline-flex items-center gap-1.5 text-sm font-medium text-slate-900">
                            <CheckCircle2 class="size-4" style="color: #22d35e" aria-hidden="true" />
                            On: a plugged-in ESP32 shows up here on its own
                        </p>
                        <p v-else class="mt-0.5 inline-flex items-center gap-1.5 text-sm font-medium text-slate-900">
                            <AlertTriangle class="size-4" style="color: #ff5a5a" aria-hidden="true" />
                            Off: set RG_DEVICE_ENROLL_KEY in .env
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <!-- One tile per state: shortcut to the filtered list -->
        <section class="grid grid-cols-2 gap-3 sm:grid-cols-4 xl:grid-cols-7">
            <StatTile
                v-for="key in DEVICE_STATUS_ORDER"
                :key="key"
                :label="DEVICE_STATUS[key].label"
                :value="summary ? (counts[key] ?? 0) : null"
                :icon="DEVICE_STATUS[key].icon"
                :color="DEVICE_STATUS[key].color"
                :hint="DEVICE_STATUS[key].hint"
                :to="{ name: 'devices', query: { status: key } }"
            />
        </section>

        <section class="grid gap-4 lg:grid-cols-5">
            <div class="card overflow-hidden lg:col-span-3">
                <div class="flex items-center justify-between border-b border-slate-200 px-5 py-3.5">
                    <h2 class="font-semibold text-slate-900">Devices</h2>
                    <RouterLink :to="{ name: 'devices' }" class="text-sm text-brand-600 hover:underline">View all</RouterLink>
                </div>
                <EmptyState
                    v-if="!loading && !devices.length"
                    :icon="Cpu"
                    title="No devices yet"
                    text="Power on an ESP32 with the fleet firmware. As soon as it joins Wi-Fi, it shows up here on its own."
                />
                <ul v-else class="max-h-96 divide-y divide-line overflow-y-auto">
                    <li v-for="d in devices" :key="d.id">
                        <RouterLink :to="{ name: 'device', params: { id: d.id } }" class="flex items-center gap-4 px-5 py-3 hover:bg-elevated">
                            <StatusBadge :value="d.status" />
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium text-slate-900">{{ d.name || d.device_uid }}</p>
                                <p class="truncate text-xs text-slate-500">
                                    {{ d.name ? `${d.device_uid} · ` : '' }}{{ d.wifi.ssid ?? 'no Wi-Fi' }} · {{ d.network.public_ip ?? 'no IP' }}
                                </p>
                            </div>
                            <RssiMeter :rssi="d.wifi.rssi" :show-value="false" />
                            <span class="w-24 text-right text-xs text-slate-500" :title="dateTime(d.heartbeat.last_at)">
                                {{ relative(d.heartbeat.last_at, now) }}
                            </span>
                        </RouterLink>
                    </li>
                </ul>
            </div>

            <div class="card overflow-hidden lg:col-span-2">
                <div class="border-b border-slate-200 px-5 py-3.5">
                    <h2 class="font-semibold text-slate-900">Recent events</h2>
                </div>
                <EmptyState v-if="!loading && !summary?.recent_events?.length" :icon="History" title="No events recorded" />
                <ol v-else class="max-h-96 divide-y divide-line overflow-y-auto">
                    <li v-for="e in summary?.recent_events ?? []" :key="e.id" class="px-5 py-3">
                        <div class="flex items-center justify-between gap-3">
                            <p class="text-sm font-medium text-slate-900">{{ EVENT_LABELS[e.type] ?? e.type }}</p>
                            <span class="shrink-0 text-xs text-slate-500" :title="dateTime(e.created_at)">{{ relative(e.created_at, now) }}</span>
                        </div>
                        <p class="mt-0.5 truncate text-xs text-slate-500">
                            <RouterLink v-if="e.device" :to="{ name: 'device', params: { id: e.device.id } }" class="text-brand-600 hover:underline">
                                {{ e.device.name || e.device.device_uid }}
                            </RouterLink>
                            <template v-if="describeEvent(e)"> · {{ describeEvent(e) }}</template>
                            <template v-if="e.performed_by"> · by {{ e.performed_by }}</template>
                        </p>
                    </li>
                </ol>
            </div>
        </section>
    </div>
</template>
