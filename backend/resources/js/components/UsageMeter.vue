<script setup>
import { computed } from 'vue';
import { Gauge } from 'lucide-vue-next';

// Single-measure meter: usage against an optional limit.
const props = defineProps({
    label: { type: String, required: true },
    used: { type: Number, default: 0 },
    limit: { type: Number, default: null },
    format: { type: Function, required: true },
});

const ratio = computed(() => (props.limit ? Math.min(1, props.used / props.limit) : null));
const reached = computed(() => props.limit !== null && props.used >= props.limit);
const percent = computed(() => (ratio.value === null ? null : Math.floor((props.used / props.limit) * 100)));
</script>

<template>
    <div>
        <div class="flex items-baseline justify-between gap-3 text-sm">
            <span class="text-slate-500">{{ label }}</span>
            <span class="num text-slate-900">
                {{ format(used) }}
                <span class="text-slate-500">/ {{ limit === null ? 'no limit' : format(limit) }}</span>
            </span>
        </div>
        <div
            v-if="limit !== null"
            class="mt-1.5 h-2.5 overflow-hidden rounded-none border border-line bg-black"
            role="meter"
            :aria-label="label"
            :aria-valuenow="used"
            :aria-valuemin="0"
            :aria-valuemax="limit"
        >
            <div
                class="h-full transition-[width]"
                :style="{ width: `${(ratio ?? 0) * 100}%`, background: reached ? '#ff8a4c' : '#54a2ff', minWidth: used > 0 ? '4px' : '0' }"
            />
        </div>
        <p v-if="limit !== null" class="mt-1 flex items-center gap-1 text-xs text-slate-500">
            <template v-if="reached"><Gauge class="size-3.5" style="color: #ff8a4c" /> Limit reached</template>
            <template v-else>{{ percent }}% used</template>
        </p>
    </div>
</template>
