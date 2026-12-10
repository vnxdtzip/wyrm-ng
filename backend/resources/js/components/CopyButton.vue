<script setup>
import { ref } from 'vue';
import { Check, Copy } from 'lucide-vue-next';

const props = defineProps({
    text: { type: String, required: true },
    label: { type: String, default: 'Copy' },
});
const copied = ref(false);

async function copy() {
    try {
        await navigator.clipboard.writeText(props.text);
    } catch {
        // navigator.clipboard needs HTTPS or localhost; fall back to a hidden textarea.
        const area = document.createElement('textarea');
        area.value = props.text;
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        document.execCommand('copy');
        area.remove();
    }
    copied.value = true;
    setTimeout(() => (copied.value = false), 2000);
}
</script>

<template>
    <button type="button" class="btn-secondary btn-sm" @click="copy">
        <component :is="copied ? Check : Copy" class="size-3.5" />
        {{ copied ? 'Copied' : label }}
    </button>
</template>
