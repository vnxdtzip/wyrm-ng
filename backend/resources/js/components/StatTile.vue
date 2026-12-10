<script setup>
import { number } from '@/lib/format';

defineProps({
    label: { type: String, required: true },
    value: { type: [Number, String], default: null },
    icon: { type: [Object, Function], default: null },
    color: { type: String, default: '#8c8c98' },
    hint: { type: String, default: '' },
    to: { type: [String, Object], default: null },
});
</script>

<template>
    <component
        :is="to ? 'RouterLink' : 'div'"
        :to="to"
        class="card flex flex-col gap-2 p-4"
        :class="to ? 'transition hover:border-slate-300 hover:shadow' : ''"
        :title="hint"
    >
        <span class="flex items-center gap-2 text-sm text-slate-600">
            <component :is="icon" v-if="icon" class="size-4 shrink-0" :style="{ color }" :stroke-width="2.25" aria-hidden="true" />
            {{ label }}
        </span>
        <span class="text-2xl font-semibold text-slate-900">{{ value === null ? '—' : number(value) }}</span>
    </component>
</template>
