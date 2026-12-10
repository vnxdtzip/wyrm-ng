<script setup>
import { computed } from 'vue';
import { CheckCircle2, Construction } from 'lucide-vue-next';
import { UPCOMING_MODULES } from '@/lib/modules';

const props = defineProps({ module: { type: String, required: true } });
const info = computed(() => UPCOMING_MODULES[props.module]);
</script>

<template>
    <div class="mx-auto max-w-2xl">
        <div v-if="info" class="card p-8">
            <div class="flex items-center gap-3">
                <span class="grid size-10 place-items-center rounded-md border border-line bg-elevated text-accent"><Construction class="size-5" /></span>
                <div>
                    <h2 class="text-lg font-semibold text-slate-900">{{ info.title }}</h2>
                    <p class="text-sm text-slate-500">Planned for Phase {{ info.phase }}</p>
                </div>
            </div>
            <p class="mt-5 text-slate-700">{{ info.summary }}</p>
            <ul class="mt-4 space-y-2">
                <li v-for="f in info.features" :key="f" class="flex items-start gap-2 text-sm text-slate-600">
                    <CheckCircle2 class="mt-0.5 size-4 shrink-0 text-slate-300" /> {{ f }}
                </li>
            </ul>
        </div>
        <p v-else class="text-slate-500">Unknown module.</p>
    </div>
</template>
