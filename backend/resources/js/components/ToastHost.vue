<script setup>
import { AlertCircle, CheckCircle2, X } from 'lucide-vue-next';
import { dismiss, toasts } from '@/lib/toast';
</script>

<template>
    <div class="pointer-events-none fixed right-4 bottom-4 z-[2000] flex w-full max-w-sm flex-col gap-2" aria-live="polite">
        <div
            v-for="t in toasts"
            :key="t.id"
            class="card pointer-events-auto flex items-start gap-3 px-4 py-3 text-sm shadow-lg"
            :role="t.kind === 'error' ? 'alert' : 'status'"
        >
            <component
                :is="t.kind === 'error' ? AlertCircle : CheckCircle2"
                class="mt-0.5 size-4 shrink-0"
                :style="{ color: t.kind === 'error' ? '#ff5a5a' : '#22d35e' }"
            />
            <span class="flex-1 text-slate-800">{{ t.message }}</span>
            <button class="text-slate-400 hover:text-slate-700" aria-label="Close" @click="dismiss(t.id)">
                <X class="size-4" />
            </button>
        </div>
    </div>
</template>
