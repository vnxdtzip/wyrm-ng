<script setup>
import { locale, setLocale } from '../lib/i18n';
</script>

<template>
    <div class="flex items-center gap-1 font-mono text-xs tracking-widest uppercase select-none">
        <button
            type="button"
            class="px-1"
            :class="locale === 'pt' ? 'text-accent' : 'text-slate-500 hover:text-slate-900'"
            @click="setLocale('pt')"
        >PT</button>
        <span class="text-slate-700">/</span>
        <button
            type="button"
            class="px-1"
            :class="locale === 'en' ? 'text-accent' : 'text-slate-500 hover:text-slate-900'"
            @click="setLocale('en')"
        >EN</button>
    </div>
</template>
