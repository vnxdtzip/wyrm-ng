<script setup>
import { computed } from 'vue';
import { rssiLevel } from '@/lib/status';

const props = defineProps({
    rssi: { type: Number, default: null },
    showValue: { type: Boolean, default: true },
});

const level = computed(() => rssiLevel(props.rssi));
</script>

<template>
    <span class="inline-flex items-center gap-2" :title="rssi === null ? 'No signal data' : `${level.label} (${rssi} dBm)`">
        <span class="inline-flex h-3.5 items-end gap-[2px]" role="img" :aria-label="`Signal ${level.label}`">
            <span
                v-for="bar in 4"
                :key="bar"
                class="w-[3px] rounded-[1px]"
                :style="{
                    height: `${bar * 25}%`,
                    backgroundColor: level.color,
                    opacity: bar <= level.bars ? 1 : 0.2,
                }"
            />
        </span>
        <span v-if="showValue" class="num text-xs text-slate-600">{{ rssi === null ? '—' : `${rssi} dBm` }}</span>
    </span>
</template>
