<script setup>
import { RouterLink } from 'vue-router';
import { ArrowRight } from 'lucide-vue-next';
import LangToggle from '../components/LangToggle.vue';
import { t } from '../lib/i18n';
</script>

<template>
    <div class="flex min-h-screen flex-col bg-black">
        <!-- Top bar: brand + language -->
        <header class="border-b border-line">
            <div class="mx-auto flex max-w-4xl items-center px-6 py-4">
                <span class="text-lg font-bold tracking-[0.25em] text-slate-900">WYRM<span class="text-accent">-NG</span></span>
                <div class="ml-auto"><LangToggle /></div>
            </div>
        </header>

        <!-- Center: the two actions, nothing else -->
        <main class="flex flex-1 items-center justify-center px-6">
            <div class="w-full max-w-sm text-center">
                <p class="text-xs tracking-[0.35em] text-slate-500 uppercase">{{ t('Private Premium Residential Proxy') }}</p>
                <h1 class="mt-4 text-5xl font-bold tracking-tight text-slate-950">WYRM<span class="text-accent">-NG</span></h1>

                <div class="mt-10 flex flex-col gap-3">
                    <RouterLink :to="{ name: 'register' }" class="btn-primary w-full justify-center py-3 text-base">
                        {{ t('Take a key') }} <ArrowRight class="size-4" />
                    </RouterLink>
                    <RouterLink :to="{ name: 'login' }" class="btn-secondary w-full justify-center py-3 text-base">
                        {{ t('Sign in') }}
                    </RouterLink>
                </div>
            </div>
        </main>

        <!-- Minimal footer: terms/privacy only -->
        <footer class="border-t border-line">
            <div class="mx-auto flex max-w-4xl flex-wrap items-center justify-center gap-5 px-6 py-5 text-xs tracking-widest text-slate-500 uppercase">
                <RouterLink :to="{ name: 'terms' }" class="hover:text-slate-900">{{ t('Terms') }}</RouterLink>
                <RouterLink :to="{ name: 'privacy' }" class="hover:text-slate-900">{{ t('Privacy') }}</RouterLink>
            </div>
        </footer>
    </div>
</template>
