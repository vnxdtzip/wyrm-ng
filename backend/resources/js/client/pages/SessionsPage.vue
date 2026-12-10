<script setup>
import { ref, computed, onMounted } from 'vue';
import { RefreshCw, Loader2, ChevronLeft, ChevronRight } from 'lucide-vue-next';
import StatusBadge from '@/components/StatusBadge.vue';
import { bytes as fmtBytes, relative, duration, DASH } from '@/lib/format';
import { SESSION_STATUS } from '@/lib/status';
import { api } from '../lib/clientApi';
import { t, localizeMap } from '../lib/i18n';

const rows = ref([]);
const loading = ref(true);

const sessionMap = computed(() => localizeMap(SESSION_STATUS));

// Client-side pagination over the returned sessions.
const PAGE_SIZE = 15;
const page = ref(1);
const total = computed(() => rows.value.length);
const pages = computed(() => Math.max(1, Math.ceil(total.value / PAGE_SIZE)));
const paged = computed(() => rows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE));
const from = computed(() => (total.value === 0 ? 0 : (page.value - 1) * PAGE_SIZE + 1));
const to = computed(() => Math.min(page.value * PAGE_SIZE, total.value));

async function load() {
    loading.value = true;
    try {
        rows.value = (await api('/sessions')).data;
        page.value = 1;
    } finally {
        loading.value = false;
    }
}
onMounted(load);
</script>

<template>
    <div class="space-y-5">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-xl font-semibold text-slate-900">{{ t('Sessions') }}</h1>
                <p class="text-sm text-slate-500">{{ t('Your most recent proxy sessions and what they carried.') }}</p>
            </div>
            <button type="button" class="btn-ghost btn-sm" :disabled="loading" @click="load">
                <component :is="loading ? Loader2 : RefreshCw" class="size-4" :class="loading ? 'animate-spin' : ''" /> {{ t('Refresh') }}
            </button>
        </div>

        <div class="card overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th>{{ t('Destination') }}</th><th>{{ t('Exit IP') }}</th><th>{{ t('Protocol') }}</th>
                        <th class="text-right">{{ t('Traffic') }}</th><th class="text-right">{{ t('Duration') }}</th>
                        <th>{{ t('Started') }}</th><th>{{ t('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="s in paged" :key="s.id">
                        <td class="max-w-[16rem] truncate text-slate-900">{{ s.destination_host || DASH }}<span v-if="s.destination_port" class="text-slate-500">:{{ s.destination_port }}</span></td>
                        <td class="num">{{ s.exit_ip || DASH }}</td>
                        <td>{{ s.protocol }}</td>
                        <td class="num text-right">{{ fmtBytes(s.total_bytes) }}</td>
                        <td class="num text-right">{{ s.duration_seconds != null ? duration(s.duration_seconds) : DASH }}</td>
                        <td class="text-slate-500">{{ s.started_at ? relative(s.started_at) : DASH }}</td>
                        <td><StatusBadge :value="s.status" :map="sessionMap" /></td>
                    </tr>
                    <tr v-if="!loading && !rows.length"><td colspan="7" class="py-10 text-center text-slate-500">{{ t('No sessions yet.') }}</td></tr>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <div v-if="total > PAGE_SIZE" class="flex flex-wrap items-center justify-between gap-3 text-sm">
            <p class="text-slate-500">{{ t('Showing {from}–{to} of {total}', { from, to, total }) }}</p>
            <div class="flex items-center gap-2">
                <button type="button" class="btn-ghost btn-sm" :disabled="page <= 1" @click="page--">
                    <ChevronLeft class="size-4" /> {{ t('Previous') }}
                </button>
                <span class="num text-xs text-slate-500">{{ t('Page {page} of {pages}', { page, pages }) }}</span>
                <button type="button" class="btn-ghost btn-sm" :disabled="page >= pages" @click="page++">
                    {{ t('Next') }} <ChevronRight class="size-4" />
                </button>
            </div>
        </div>
    </div>
</template>
