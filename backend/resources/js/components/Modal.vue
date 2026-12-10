<script setup>
import { onMounted, onUnmounted } from 'vue';
import { X } from 'lucide-vue-next';

const props = defineProps({
    title: { type: String, required: true },
    width: { type: String, default: 'max-w-lg' },
});
const emit = defineEmits(['close']);

const onKey = (e) => {
    if (e.key === 'Escape') emit('close');
};
onMounted(() => document.addEventListener('keydown', onKey));
onUnmounted(() => document.removeEventListener('keydown', onKey));
</script>

<template>
    <Teleport to="body">
        <div class="fixed inset-0 z-[1000] flex items-start justify-center overflow-y-auto bg-black/70 p-4 backdrop-blur-sm sm:p-8" @mousedown.self="emit('close')">
            <div class="card w-full" :class="props.width" role="dialog" aria-modal="true" :aria-label="title">
                <div class="flex items-center justify-between border-b border-line px-5 py-4">
                    <h2 class="flex items-center gap-2 text-base font-semibold text-slate-900"><span class="text-accent">▸</span>{{ title }}</h2>
                    <button type="button" class="btn-ghost btn-sm" aria-label="Close" @click="emit('close')">
                        <X class="size-4" />
                    </button>
                </div>
                <div class="px-5 py-4">
                    <slot />
                </div>
                <div v-if="$slots.footer" class="flex justify-end gap-2 rounded-b-md border-t border-line bg-elevated px-5 py-3">
                    <slot name="footer" />
                </div>
            </div>
        </div>
    </Teleport>
</template>
