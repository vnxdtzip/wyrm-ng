<script setup>
import { computed } from 'vue';
import { DEVICE_STATUS } from '@/lib/status';

const props = defineProps({
    value: { type: String, default: null },
    map: { type: Object, default: () => DEVICE_STATUS },
    size: { type: String, default: 'md' },
});

const meta = computed(() => props.map[props.value] ?? { label: props.value ?? '—', color: '#8c8c98', icon: null });
</script>

<template>
    <!-- Color is never alone: icon + label, text in the regular ink. -->
    <span
        class="inline-flex items-center gap-1.5 rounded border border-line bg-elevated font-medium whitespace-nowrap text-slate-800"
        :class="size === 'lg' ? 'px-3 py-1 text-sm' : 'px-2 py-0.5 text-xs'"
        :title="meta.hint"
    >
        <component
            :is="meta.icon"
            v-if="meta.icon"
            :class="size === 'lg' ? 'size-4' : 'size-3.5'"
            class="shrink-0"
            :style="{ color: meta.color }"
            :stroke-width="2.25"
            aria-hidden="true"
        />
        {{ meta.label }}
    </span>
</template>
