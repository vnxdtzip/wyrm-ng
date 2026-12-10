<script setup>
// Label/value rows for the detail cards. Each item: { label, value, mono?, hint? }
// or a named slot `item-<key>` for custom content.
defineProps({
    items: { type: Array, required: true },
});
</script>

<template>
    <dl class="divide-y divide-line">
        <div v-for="item in items" :key="item.key ?? item.label" class="grid grid-cols-5 gap-3 py-2 text-sm">
            <dt class="col-span-2 text-slate-500" :title="item.hint">{{ item.label }}</dt>
            <dd class="col-span-3 min-w-0 break-words text-slate-900" :class="{ 'font-mono text-[13px]': item.mono }">
                <slot :name="`item-${item.key}`" :item="item">{{ item.value ?? '—' }}</slot>
            </dd>
        </div>
    </dl>
</template>
