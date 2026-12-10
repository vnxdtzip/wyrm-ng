<script setup>
import { RouterLink } from 'vue-router';
import { ArrowLeft } from 'lucide-vue-next';
import { t } from '../lib/i18n';
import LangToggle from '../components/LangToggle.vue';
</script>

<template>
    <div class="mx-auto max-w-3xl px-4 py-10">
        <div class="mb-6 flex items-center justify-between">
            <RouterLink :to="{ name: 'landing' }" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-900"><ArrowLeft class="size-4" /> {{ t('Back') }}</RouterLink>
            <LangToggle />
        </div>
        <h1 class="text-2xl font-bold text-slate-950">{{ t('Privacy Policy') }}</h1>
        <p class="mt-1 text-sm text-slate-500">{{ t('What Wyrm-ng records, why, and what it does not do with your traffic.') }}</p>

        <div class="mt-8 space-y-7 text-sm leading-relaxed text-slate-600">
            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('1. Account data') }}</h2>
                <p>{{ t('We deliberately collect as little as possible. An account has no name, email or phone. We store a') }} <strong class="text-slate-900">{{ t('hash') }}</strong> {{ t('of your access key (never the key itself), a public reference, and your proxy requests (the data allowance and exit mode you asked for, and whether they were approved or declined).') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('2. Operational logs we keep') }}</h2>
                <p class="mb-2">{{ t('To bill by the gigabyte, prevent abuse, power your usage dashboard and the 80%-usage alert, and troubleshoot, we record') }} <strong class="text-slate-900">{{ t('session metadata') }}</strong> {{ t('for each request:') }}</p>
                <ul class="list-disc space-y-1 pl-5">
                    <li>{{ t('timestamps, duration, and the exit device/IP used;') }}</li>
                    <li>{{ t('destination host and port, and the protocol;') }}</li>
                    <li>{{ t('bytes transferred (upload/download), aggregated into hourly and per-account totals;') }}</li>
                    <li>{{ t('the source IP you connect from.') }}</li>
                </ul>
                <p class="mt-3 rounded-md border border-line bg-elevated p-3 text-slate-700">{{ t('We do') }} <strong class="text-slate-900">{{ t('not') }}</strong> {{ t('inspect, retain or sell the') }} <em>{{ t('content') }}</em> {{ t('of your traffic. Request and response bodies pass through the proxy and are not stored. We are not a "no-logs" service — the metadata above is required to bill and to keep the network safe — but your payloads are yours.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('3. Retention') }}</h2>
                <p>{{ t('Session metadata and usage totals are kept for a limited period needed for billing, dispute resolution and abuse handling, then reduced or removed. Aggregated, non-identifying totals may be kept longer.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('4. Sharing') }}</h2>
                <p>{{ t('We do not sell your data. We disclose information only when required by law, to respond to valid legal process, or to investigate and stop abuse that violates our') }} <RouterLink :to="{ name: 'terms' }" class="text-accent">{{ t('Terms') }}</RouterLink> {{ t('— including protecting the residential participants who carry exit traffic.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('5. Security') }}</h2>
                <p>{{ t('Access keys are stored only as hashes. In production the API is served over HTTPS. Because your key is the only credential and cannot be recovered, keeping it secret is essential to your privacy and security.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('6. Changes') }}</h2>
                <p>{{ t('We may update this policy; the current version always applies to ongoing use.') }}</p>
            </section>

            <p class="border-t border-line pt-5 text-xs text-slate-500">{{ t('This is a product document for the Wyrm-ng service and is not legal advice.') }}</p>
        </div>
    </div>
</template>
