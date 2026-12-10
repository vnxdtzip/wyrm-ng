<script setup>
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { number } from '@/lib/format';

defineProps({ meta: { type: Object, default: null } });
const emit = defineEmits(['page']);
</script>

<template>
    <div v-if="meta && meta.total > 0" class="flex items-center justify-between gap-4 border-t border-slate-200 px-4 py-3 text-sm text-slate-600">
        <span class="num">{{ number(meta.from) }}–{{ number(meta.to) }} of {{ number(meta.total) }}</span>
        <div v-if="meta.last_page > 1" class="flex items-center gap-1">
            <button class="btn-secondary btn-sm" :disabled="meta.current_page <= 1" aria-label="Previous page" @click="emit('page', meta.current_page - 1)">
                <ChevronLeft class="size-4" />
            </button>
            <span class="num px-2">{{ meta.current_page }} / {{ meta.last_page }}</span>
            <button class="btn-secondary btn-sm" :disabled="meta.current_page >= meta.last_page" aria-label="Next page" @click="emit('page', meta.current_page + 1)">
                <ChevronRight class="size-4" />
            </button>
        </div>
    </div>
</template>
