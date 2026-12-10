<script setup>
defineProps({
    icon: { type: [Object, Function], default: null },
    title: { type: String, required: true },
    text: { type: String, default: '' },
});
</script>

<template>
    <div class="flex flex-col items-center justify-center gap-2 px-6 py-12 text-center">
        <component :is="icon" v-if="icon" class="size-8 text-slate-500" aria-hidden="true" />
        <p class="font-medium text-slate-700">{{ title }}</p>
        <p v-if="text" class="max-w-md text-sm text-slate-500">{{ text }}</p>
        <slot />
    </div>
</template>
