<script setup>
import { computed } from 'vue';
import { DEVICE_STATUS, DEVICE_STATUS_ORDER } from '@/lib/status';
import { number } from '@/lib/format';

// Thin segmented bar: the whole fleet split by state, with a legend.
const props = defineProps({
    counts: { type: Object, required: true },
});

const total = computed(() => DEVICE_STATUS_ORDER.reduce((sum, key) => sum + (props.counts[key] ?? 0), 0));
const parts = computed(() =>
    DEVICE_STATUS_ORDER.map((key) => ({ key, value: props.counts[key] ?? 0, ...DEVICE_STATUS[key] })).filter((p) => p.value > 0),
);
const percent = (v) => (total.value ? Math.round((v / total.value) * 100) : 0);
</script>

<template>
    <div>
        <div
            class="flex h-2.5 w-full gap-[2px] overflow-hidden rounded-none border border-line bg-black"
            role="img"
            :aria-label="parts.map((p) => `${p.label}: ${p.value}`).join(', ') || 'No devices'"
        >
            <div
                v-for="part in parts"
                :key="part.key"
                class="h-full"
                :style="{ flexGrow: part.value, backgroundColor: part.color }"
                :title="`${part.label}: ${part.value} (${percent(part.value)}%)`"
            />
        </div>
        <ul class="mt-3 flex flex-wrap gap-x-4 gap-y-1.5 text-xs text-slate-600">
            <li v-for="part in parts" :key="part.key" class="inline-flex items-center gap-1.5">
                <component :is="part.icon" class="size-3.5" :style="{ color: part.color }" :stroke-width="2.25" aria-hidden="true" />
                {{ part.label }} <span class="num font-medium text-slate-900">{{ number(part.value) }}</span>
            </li>
            <li v-if="!parts.length" class="text-slate-400">No devices registered</li>
        </ul>
    </div>
</template>
