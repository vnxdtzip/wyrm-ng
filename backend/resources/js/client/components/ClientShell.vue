<script setup>
import { onMounted, onUnmounted, computed } from 'vue';
import { RouterLink, RouterView, useRouter } from 'vue-router';
import { LayoutDashboard, Activity, BarChart3, Terminal, LogOut, AlertTriangle, Clock } from 'lucide-vue-next';
import { clientAuth, signOut, refreshMe } from '../lib/clientAuth';
import { t } from '../lib/i18n';
import LangToggle from './LangToggle.vue';

const router = useRouter();

const nav = [
    { name: 'dashboard', label: 'Dashboard', icon: LayoutDashboard },
    { name: 'usage', label: 'Traffic', icon: BarChart3 },
    { name: 'sessions', label: 'Sessions', icon: Activity },
    { name: 'api', label: 'API guide', icon: Terminal },
];

const me = computed(() => clientAuth.me ?? {});
const alertTriggered = computed(() => me.value.alert?.triggered === true);
const noProxy = computed(() => me.value.allocated === false);
const requestPending = computed(() => !!me.value.request?.pending);

let timer = null;
onMounted(() => {
    timer = setInterval(() => refreshMe().catch(() => {}), 15000);
});
onUnmounted(() => clearInterval(timer));

function logout() {
    signOut();
    router.push({ name: 'landing' });
}
</script>

<template>
    <div class="min-h-full">
        <header class="sticky top-0 z-40 border-b border-line bg-surface/95 backdrop-blur">
            <div class="mx-auto flex max-w-6xl items-center gap-4 px-4 py-3">
                <RouterLink :to="{ name: 'dashboard' }" class="flex items-center gap-2 text-accent">
                    <span class="text-lg font-bold tracking-widest">WYRM<span class="text-slate-500">-NG</span></span>
                </RouterLink>
                <nav class="ml-4 hidden items-center gap-1 md:flex">
                    <RouterLink
                        v-for="item in nav"
                        :key="item.name"
                        :to="{ name: item.name }"
                        class="flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm text-slate-600 hover:bg-elevated hover:text-slate-900"
                        active-class="bg-elevated !text-accent"
                    >
                        <component :is="item.icon" class="size-4" /> {{ t(item.label) }}
                    </RouterLink>
                </nav>
                <div class="ml-auto flex items-center gap-3">
                    <LangToggle />
                    <span class="hidden font-mono text-xs text-slate-500 sm:inline">{{ me.client?.public_ref }}</span>
                    <button type="button" class="btn-ghost btn-sm" @click="logout"><LogOut class="size-4" /> {{ t('Sign out') }}</button>
                </div>
            </div>
            <!-- Mobile nav -->
            <nav class="flex items-center gap-1 overflow-x-auto border-t border-line px-2 py-1 md:hidden">
                <RouterLink
                    v-for="item in nav"
                    :key="item.name"
                    :to="{ name: item.name }"
                    class="flex shrink-0 items-center gap-1.5 rounded-md px-3 py-1.5 text-xs text-slate-600"
                    active-class="bg-elevated !text-accent"
                >
                    <component :is="item.icon" class="size-4" /> {{ t(item.label) }}
                </RouterLink>
            </nav>
        </header>

        <main class="mx-auto max-w-6xl px-4 py-6">
            <div
                v-if="requestPending"
                class="mb-5 flex items-start gap-3 rounded-md border border-line bg-elevated px-4 py-3 text-sm text-slate-700"
            >
                <Clock class="mt-0.5 size-4 shrink-0 text-st-provisioning" />
                <div>
                    <p class="font-medium text-slate-900">{{ t('Request awaiting approval') }}</p>
                    <p class="text-slate-500">{{ t('An operator is reviewing your proxy request. Your credentials and usage appear here once it is approved.') }}</p>
                </div>
            </div>
            <div
                v-else-if="noProxy"
                class="mb-5 flex items-start gap-3 rounded-md border border-line bg-elevated px-4 py-3 text-sm text-slate-700"
            >
                <Clock class="mt-0.5 size-4 shrink-0 text-st-provisioning" />
                <div class="flex-1">
                    <p class="font-medium text-slate-900">{{ t('No proxy allocated yet') }}</p>
                    <p class="text-slate-500">{{ t('Request a proxy from the dashboard to get started.') }}</p>
                </div>
                <RouterLink :to="{ name: 'dashboard' }" class="btn-primary btn-sm shrink-0">{{ t('Request a proxy') }}</RouterLink>
            </div>
            <div
                v-else-if="alertTriggered"
                class="mb-5 flex items-start gap-3 rounded-md border border-brand-100 bg-accent-dim/40 px-4 py-3 text-sm"
            >
                <AlertTriangle class="mt-0.5 size-4 shrink-0 text-accent-strong" />
                <div class="flex-1">
                    <p class="font-medium text-accent-strong">{{ t("You've used {percent}% of your allowance", { percent: me.alert?.used_percent }) }}</p>
                    <p class="text-slate-600">{{ t('Sessions stop when the allowance runs out. You can request a new proxy once it does.') }}</p>
                </div>
            </div>

            <RouterView />
        </main>
    </div>
</template>
