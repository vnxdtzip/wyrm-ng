<script setup>
import { computed, ref } from 'vue';
import { bytes as fmtBytes, date as fmtDate } from '@/lib/format';
import { t } from '../lib/i18n';

// Daily stacked bars: download (blue) + upload (amber). Identity never rests on
// colour alone — a legend names both series and the hover tooltip labels them.
const props = defineProps({
    series: { type: Array, default: () => [] }, // [{date, upload_bytes, download_bytes, total_bytes}]
});

const DL = '#54a2ff';
const UP = '#f99c00';

const W = 720;
const H = 240;
const PAD = { top: 12, right: 8, bottom: 26, left: 56 };
const plotW = W - PAD.left - PAD.right;
const plotH = H - PAD.top - PAD.bottom;

const max = computed(() => Math.max(1, ...props.series.map((d) => d.total_bytes)));
const step = computed(() => (props.series.length ? plotW / props.series.length : plotW));
const barW = computed(() => Math.max(1, Math.min(22, step.value * 0.62)));

function y(v) {
    return PAD.top + plotH - (v / max.value) * plotH;
}
function x(i) {
    return PAD.left + i * step.value + (step.value - barW.value) / 2;
}

// Three gridlines.
const ticks = computed(() => [0, 0.5, 1].map((f) => ({ v: max.value * f, y: y(max.value * f) })));

const hover = ref(null);
function onEnter(d, i, ev) {
    hover.value = { d, x: x(i) + barW.value / 2, rectX: PAD.left + i * step.value };
}
</script>

<template>
    <div>
        <div class="mb-2 flex items-center gap-4 text-xs text-slate-500">
            <span class="flex items-center gap-1.5"><span class="inline-block size-2.5" :style="{ background: DL }" /> {{ t('Download') }}</span>
            <span class="flex items-center gap-1.5"><span class="inline-block size-2.5" :style="{ background: UP }" /> {{ t('Upload') }}</span>
        </div>
        <div class="relative">
            <svg :viewBox="`0 0 ${W} ${H}`" class="w-full" role="img" :aria-label="t('Daily traffic')">
                <!-- gridlines + y labels -->
                <g v-for="tk in ticks" :key="tk.v">
                    <line :x1="PAD.left" :x2="W - PAD.right" :y1="tk.y" :y2="tk.y" stroke="#26262c" stroke-width="1" />
                    <text :x="PAD.left - 8" :y="tk.y + 3" text-anchor="end" fill="#72727e" font-size="10" class="num">{{ fmtBytes(tk.v) }}</text>
                </g>
                <!-- bars -->
                <g v-for="(d, i) in series" :key="d.date">
                    <!-- download (bottom) -->
                    <rect :x="x(i)" :y="y(d.download_bytes)" :width="barW" :height="Math.max(0, plotH + PAD.top - y(d.download_bytes))" :fill="DL" />
                    <!-- upload (top, 2px gap) -->
                    <rect
                        v-if="d.upload_bytes > 0"
                        :x="x(i)"
                        :y="y(d.total_bytes)"
                        :width="barW"
                        :height="Math.max(0, y(d.download_bytes) - y(d.total_bytes) - 2)"
                        :fill="UP"
                    />
                    <!-- hover hit area -->
                    <rect :x="PAD.left + i * step" :y="PAD.top" :width="step" :height="plotH" fill="transparent" @mouseenter="onEnter(d, i, $event)" @mouseleave="hover = null" />
                </g>
                <line :x1="PAD.left" :x2="W - PAD.right" :y1="y(0)" :y2="y(0)" stroke="#363640" stroke-width="1" />
            </svg>
            <div
                v-if="hover"
                class="pointer-events-none absolute z-10 w-40 -translate-x-1/2 rounded-md border border-line bg-elevated px-3 py-2 text-xs shadow-lg"
                :style="{ left: `${(hover.x / W) * 100}%`, top: '0' }"
            >
                <p class="mb-1 font-medium text-slate-900">{{ fmtDate(hover.d.date) }}</p>
                <p class="flex justify-between text-slate-500"><span>{{ t('Download') }}</span><span class="num text-slate-800">{{ fmtBytes(hover.d.download_bytes) }}</span></p>
                <p class="flex justify-between text-slate-500"><span>{{ t('Upload') }}</span><span class="num text-slate-800">{{ fmtBytes(hover.d.upload_bytes) }}</span></p>
                <p class="mt-1 flex justify-between border-t border-line pt-1 text-slate-500"><span>{{ t('Total') }}</span><span class="num text-slate-900">{{ fmtBytes(hover.d.total_bytes) }}</span></p>
            </div>
        </div>
    </div>
</template>
