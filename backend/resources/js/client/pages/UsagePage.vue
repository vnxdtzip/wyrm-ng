<script setup>
import { ref, onMounted } from 'vue';
import UsageChart from '../components/UsageChart.vue';
import UsageMeter from '@/components/UsageMeter.vue';
import { bytes as fmtBytes } from '@/lib/format';
import { api } from '../lib/clientApi';
import { t } from '../lib/i18n';

const data = ref(null);
const loading = ref(true);
const range = ref(30);

async function load() {
    loading.value = true;
    const to = new Date();
    const from = new Date();
    from.setDate(from.getDate() - (range.value - 1));
    try {
        data.value = (await api('/usage', { query: { from: from.toISOString().slice(0, 10), to: to.toISOString().slice(0, 10) } })).data;
    } finally {
        loading.value = false;
    }
}

function totals(key) {
    return (data.value?.series ?? []).reduce((s, d) => s + d[key], 0);
}

onMounted(load);
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-xl font-semibold text-slate-900">{{ t('Traffic') }}</h1>
                <p class="text-sm text-slate-500">{{ t('Daily download and upload across your account.') }}</p>
            </div>
            <div class="flex gap-1">
                <button
                    v-for="d in [7, 30, 90]" :key="d" type="button"
                    class="rounded-md border px-3 py-1.5 text-sm"
                    :class="range === d ? 'border-accent text-accent' : 'border-line-strong text-slate-600'"
                    @click="range = d; load()"
                >{{ d }}d</button>
            </div>
        </div>

        <div v-if="data" class="grid gap-4 sm:grid-cols-3">
            <div class="card p-4"><p class="text-sm text-slate-500">{{ t('Total') }}</p><p class="num text-2xl text-slate-900">{{ fmtBytes(totals('total_bytes')) }}</p></div>
            <div class="card p-4"><p class="text-sm text-slate-500">{{ t('Download') }}</p><p class="num text-2xl text-slate-900">{{ fmtBytes(totals('download_bytes')) }}</p></div>
            <div class="card p-4"><p class="text-sm text-slate-500">{{ t('Upload') }}</p><p class="num text-2xl text-slate-900">{{ fmtBytes(totals('upload_bytes')) }}</p></div>
        </div>

        <div v-if="data?.account" class="card p-5">
            <UsageMeter :label="t('Allowance used')" :used="data.account.used_bytes" :limit="data.account.max_total_bytes" :format="fmtBytes" />
        </div>

        <div class="card p-5">
            <UsageChart :series="data?.series ?? []" />
        </div>
    </div>
</template>
