<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
    Activity,
    BarChart3,
    Cpu,
    FileClock,
    HardDrive,
    LayoutDashboard,
    LogOut,
    Map,
    Menu,
    Network,
    Settings,
    UserRound,
    Users,
    X,
} from 'lucide-vue-next';
import { auth, logout, ROLE_LABELS } from '@/lib/auth';
import { live, now } from '@/lib/live';
import { relative } from '@/lib/format';
import { UPCOMING_MODULES } from '@/lib/modules';
import ToastHost from './ToastHost.vue';

const route = useRoute();
const router = useRouter();
const mobileOpen = ref(false);
watch(() => route.fullPath, () => (mobileOpen.value = false));

// The 11 modules of the spec (§3). Modules from later phases open a page that
// explains what they will do.
const sections = [
    {
        title: 'Overview',
        items: [{ label: 'Dashboard', icon: LayoutDashboard, to: { name: 'dashboard' } }],
    },
    {
        title: 'Residential network',
        items: [
            { label: 'Devices', icon: Cpu, to: { name: 'devices' }, match: ['devices', 'device'] },
            { label: 'Map', icon: Map, to: { name: 'map' } },
        ],
    },
    {
        title: 'Proxy',
        items: [
            { label: 'Clients', icon: Users, to: { name: 'clients' } },
            { label: 'Proxy accounts', icon: UserRound, to: { name: 'proxy-accounts' }, match: ['proxy-accounts', 'proxy-account', 'proxy-account-new', 'proxy-account-edit'] },
            { label: 'Sessions', icon: Activity, to: { name: 'sessions' } },
            { label: 'Traffic usage', icon: BarChart3, to: { name: 'usage' } },
        ],
    },
    {
        title: 'System',
        items: [
            { label: 'Firmware', icon: HardDrive, to: { name: 'soon', params: { module: 'firmware' } }, phase: 6 },
            { label: 'Logs & audit', icon: FileClock, to: { name: 'soon', params: { module: 'logs' } }, phase: 6 },
            { label: 'Settings', icon: Settings, to: { name: 'soon', params: { module: 'configuracoes' } }, phase: 6 },
        ],
    },
];

function isActive(item) {
    if (item.to.name === 'soon') return route.name === 'soon' && route.params.module === item.to.params.module;
    return (item.match ?? [item.to.name]).includes(route.name);
}

const pageTitle = computed(() =>
    route.name === 'soon' ? (UPCOMING_MODULES[route.params.module]?.title ?? 'Coming soon') : route.meta.title,
);

const freshness = computed(() => {
    if (live.failing) return { text: 'No connection to the server', color: '#ff5a5a', pulse: false };
    if (!live.lastUpdated) return { text: 'Loading…', color: '#8c8c98', pulse: false };
    return { text: `Live · updated ${relative(live.lastUpdated, now.value)}`, color: '#22d35e', pulse: true };
});

async function signOut() {
    await logout();
    router.push({ name: 'login' });
}
</script>

<template>
    <div class="flex h-full">
        <!-- Sidebar -->
        <aside
            class="fixed inset-y-0 left-0 z-40 flex w-64 flex-col border-r border-line bg-surface text-slate-600 transition-transform lg:static lg:translate-x-0"
            :class="mobileOpen ? 'translate-x-0' : '-translate-x-full'"
        >
            <div class="flex h-16 items-center gap-3 border-b border-line px-5">
                <span class="grid size-9 place-items-center rounded bg-accent font-bold text-black">
                    <Network class="size-5" />
                </span>
                <div class="leading-tight">
                    <p class="text-sm font-semibold tracking-wide text-slate-900">WYRM-NG</p>
                    <p class="text-xs text-slate-500">admin panel</p>
                </div>
                <button class="ml-auto text-slate-400 lg:hidden" aria-label="Close menu" @click="mobileOpen = false">
                    <X class="size-5" />
                </button>
            </div>

            <nav class="flex-1 space-y-6 overflow-y-auto px-3 py-4">
                <div v-for="section in sections" :key="section.title">
                    <p class="mb-1.5 px-3 text-[11px] font-semibold tracking-widest text-slate-500 uppercase">{{ section.title }}</p>
                    <RouterLink
                        v-for="item in section.items"
                        :key="item.label"
                        :to="item.to"
                        class="group flex items-center gap-3 border-l-2 px-3 py-2 text-sm transition"
                        :class="isActive(item) ? 'border-accent bg-elevated text-accent' : 'border-transparent hover:bg-elevated hover:text-slate-900'"
                    >
                        <component :is="item.icon" class="size-4 shrink-0" :class="item.phase ? 'opacity-50' : ''" />
                        <span :class="item.phase && !isActive(item) ? 'text-slate-500' : ''">{{ item.label }}</span>
                        <span v-if="item.phase" class="ml-auto rounded border border-line px-1.5 py-0.5 text-[10px] text-slate-500">F{{ item.phase }}</span>
                    </RouterLink>
                </div>
            </nav>

            <div class="border-t border-line p-3">
                <div class="flex items-center gap-3 rounded px-2 py-2">
                    <span class="grid size-8 place-items-center rounded border border-line bg-elevated text-xs font-semibold text-accent uppercase">
                        {{ auth.user?.name?.slice(0, 2) }}
                    </span>
                    <div class="min-w-0 flex-1 leading-tight">
                        <p class="truncate text-sm text-slate-900">{{ auth.user?.name }}</p>
                        <p class="truncate text-xs text-slate-500">{{ ROLE_LABELS[auth.user?.role] ?? auth.user?.role }}</p>
                    </div>
                    <button class="rounded p-1.5 text-slate-400 hover:bg-elevated hover:text-slate-900" title="Sign out" aria-label="Sign out" @click="signOut">
                        <LogOut class="size-4" />
                    </button>
                </div>
            </div>
        </aside>
        <div v-if="mobileOpen" class="fixed inset-0 z-30 bg-black/70 lg:hidden" @click="mobileOpen = false" />

        <!-- Main -->
        <div class="flex min-w-0 flex-1 flex-col">
            <header class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-line bg-black/80 px-4 backdrop-blur sm:px-6">
                <button class="btn-ghost btn-sm lg:hidden" aria-label="Open menu" @click="mobileOpen = true">
                    <Menu class="size-5" />
                </button>
                <h1 class="flex min-w-0 items-center gap-2 truncate text-lg font-semibold text-slate-900">
                    <span class="text-accent">▸</span><span class="truncate">{{ pageTitle }}</span>
                </h1>
                <span class="ml-auto inline-flex items-center gap-2 text-xs text-slate-500" aria-live="off">
                    <span class="relative flex size-2">
                        <span v-if="freshness.pulse" class="absolute inline-flex size-full animate-ping rounded-full opacity-60" :style="{ backgroundColor: freshness.color }" />
                        <span class="relative inline-flex size-2 rounded-full" :style="{ backgroundColor: freshness.color }" />
                    </span>
                    <span class="hidden sm:inline">{{ freshness.text }}</span>
                </span>
            </header>

            <main class="flex-1 overflow-y-auto p-4 sm:p-6">
                <RouterView />
            </main>
        </div>

        <ToastHost />
    </div>
</template>
